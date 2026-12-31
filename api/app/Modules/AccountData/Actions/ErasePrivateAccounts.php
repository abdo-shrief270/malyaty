<?php

namespace App\Modules\AccountData\Actions;

use App\Modules\AccountData\Support\StoredFiles;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Removes the private accounts a user has in the workspaces of others, with everything recorded in them.
 *
 * Three kinds of private transactions are also part of something shared: one that pays a due, one recorded for a repeating
 * item of everybody, and one whose other side is on an account of somebody else. Without them the due would no longer be
 * paid and the transfer would come from nowhere. Of those the amount and the day stay, which the others see already, on an
 * account without a name that nobody can open; what it was for goes.
 *
 * It writes with plain queries on purpose. The Actions of those modules log what they delete, tell each other about it and
 * refuse most of it (a posted transaction is voided, never deleted), and here nothing may be left to tell.
 */
final class ErasePrivateAccounts
{
    public function __construct(private readonly WorkspaceContext $context, private readonly Quota $quota) {}

    public function handle(string $userId): void
    {
        $workspaceIds = $this->context->withoutTenancy(fn () => DB::table('accounts')->where('owner_user_id', $userId)->distinct()->pluck('workspace_id'));

        foreach (Workspace::withTrashed()->findMany($workspaceIds) as $workspace) {
            $this->context->runAs($workspace, fn () => DB::transaction(fn () => $this->inWorkspace($workspace->id, $userId)));
        }
    }

    private function inWorkspace(string $workspaceId, string $userId): void
    {
        $accounts = fn (): Builder => DB::table('accounts')->where('workspace_id', $workspaceId)->where('owner_user_id', $userId);
        $entries = fn (): Builder => DB::table('transactions')->where('transactions.workspace_id', $workspaceId)->whereIn('transactions.account_id', $accounts()->select('id'));
        $accounts()->orderBy('id')->lockForUpdate()->pluck('id');

        $this->deleteFiles($workspaceId, $entries);
        DB::table('taggables')->where('workspace_id', $workspaceId)->where('taggable_type', 'transaction')->whereIn('taggable_id', $entries()->select('transactions.id'))->delete();
        // With their days. One day of a shared item can still have been paid from here, and that transaction is kept below.
        DB::table('scheduled_items')->where('workspace_id', $workspaceId)->whereIn('account_id', $accounts()->select('id'))->delete();
        DB::table('reconciliations')->where('workspace_id', $workspaceId)->whereIn('account_id', $accounts()->select('id'))->delete();

        $entries()
            ->whereNotExists(fn (Builder $payment) => $payment->from('due_payments')->whereColumn('due_payments.transaction_id', 'transactions.id'))
            ->whereNotExists(fn (Builder $day) => $day->from('scheduled_occurrences')->whereColumn('scheduled_occurrences.transaction_id', 'transactions.id'))
            ->whereNotExists(fn (Builder $side) => $side->from('transactions as other')
                ->whereColumn('other.transfer_group_id', 'transactions.transfer_group_id')
                ->whereColumn('other.id', '<>', 'transactions.id')
                ->whereNotIn('other.account_id', $accounts()->select('id')))
            ->delete();

        // What is left is part of something shared.
        DB::table('transaction_lines')->where('workspace_id', $workspaceId)->whereIn('transaction_id', $entries()->select('transactions.id'))
            ->update(['category_id' => null, 'project_id' => null, 'department_id' => null, 'cost_center_id' => null, 'note' => null]);
        $entries()->update([
            'description' => null, 'source_ref' => null, 'fingerprint' => null, 'search_key' => '', 'meta' => '{}',
            // Set for a void one and for no other. The person of a payment is the person of the due, which everybody sees.
            'void_reason' => DB::raw("case when void_reason is null then null else '' end"),
            'contact_id' => DB::raw("case when type = 'transfer' then null else contact_id end"),
        ]);
        $accounts()->whereNotExists(fn (Builder $entry) => $entry->from('transactions')->whereColumn('transactions.account_id', 'accounts.id'))->delete();
        $accounts()->update([
            'name' => '-', 'institution' => null, 'last_four' => null, 'is_archived' => true, 'include_in_safe_to_spend' => false,
            'opening_balance_amount' => 0,
            // The nightly check wants every balance to be the sum of what is posted.
            'current_balance_amount' => DB::raw("(select coalesce(sum(case t.direction when 'in' then t.amount else -t.amount end), 0) from transactions t where t.account_id = accounts.id and t.status = 'posted')"),
        ]);
    }

    /**
     * @param  Closure(): Builder  $entries
     */
    private function deleteFiles(string $workspaceId, Closure $entries): void
    {
        $files = DB::table('attachments')->where('workspace_id', $workspaceId)->where('attachable_type', 'transaction')
            ->whereIn('attachable_id', $entries()->select('transactions.id'))->get(['id', 'disk', 'path', 'size']);
        foreach ($files as $file) {
            StoredFiles::delete((string) $file->disk, (string) $file->path);
        }
        foreach ($files->pluck('id')->chunk(1000) as $ids) {
            DB::table('attachments')->whereIn('id', $ids)->delete();
        }
        if ($files->isNotEmpty()) {
            $this->quota->release('storage_bytes', (int) $files->sum('size'));
        }
    }
}
