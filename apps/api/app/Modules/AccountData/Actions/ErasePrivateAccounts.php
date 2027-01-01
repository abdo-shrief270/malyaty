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
 * Five kinds of private transactions are also part of something of others: one that pays a due or the zakat of somebody else, one recorded for a
 * repeating item of everybody, one that was put aside for a goal, and one whose other side is on an account of somebody else. Without
 * them the due would no longer be paid and the transfer would come from nowhere. Of those the amount and the day stay, which the others see already, on an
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
        // A certificate of everybody that paid into an account which was hidden later. A holding is locked before its account.
        DB::table('holdings')->where('workspace_id', $workspaceId)->whereIn('payout_account_id', $accounts()->select('id'))->update(['payout_account_id' => null]);
        $accounts()->orderBy('id')->lockForUpdate()->pluck('id');

        $this->deleteFiles($workspaceId, $entries);
        DB::table('taggables')->where('workspace_id', $workspaceId)->where('taggable_type', 'transaction')->whereIn('taggable_id', $entries()->select('transactions.id'))->delete();
        $this->repeating($workspaceId, $userId, $entries);
        $this->shared($workspaceId, $entries);
        DB::table('reconciliations')->where('workspace_id', $workspaceId)->whereIn('account_id', $accounts()->select('id'))->delete();

        foreach (['card_rewards', 'card_statements', 'credit_cards'] as $ofCards) {
            DB::table($ofCards)->where('workspace_id', $workspaceId)->whereIn('account_id', $accounts()->select('id'))->delete();
        }

        // What was hidden after it was chosen for a goal. The contributions of a deleted goal count nowhere.
        DB::table('savings_goals')->where('workspace_id', $workspaceId)->whereIn('account_id', $accounts()->select('id'))->update(['account_id' => null]);
        DB::table('goal_contributions')->where('workspace_id', $workspaceId)->whereIn('transaction_id', $entries()->select('transactions.id'))
            ->whereIn('goal_id', DB::table('savings_goals')->where('workspace_id', $workspaceId)->whereNotNull('deleted_at')->select('id'))->delete();

        // What was filled in and when is everybody's and stays, without the money, which the others never saw.
        DB::table('asset_logs')->where('workspace_id', $workspaceId)->whereIn('transaction_id', $entries()->select('transactions.id'))->update(['transaction_id' => null]);

        $entries()
            ->whereNotExists(fn (Builder $part) => $part->from('goal_contributions')->whereColumn('goal_contributions.transaction_id', 'transactions.id'))
            ->whereNotExists(fn (Builder $payment) => $payment->from('due_payments')->whereColumn('due_payments.transaction_id', 'transactions.id'))
            ->whereNotExists(fn (Builder $zakat) => $zakat->from('zakat_payments')->whereColumn('zakat_payments.transaction_id', 'transactions.id'))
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
            'description' => null, 'branch_id' => null, 'source_ref' => null, 'fingerprint' => null, 'search_key' => '', 'meta' => '{}',
            // Set for a void one and for no other. The person of a payment is the person of the due, which everybody sees; of a day of a
            // repeating item they see nothing.
            'void_reason' => DB::raw("case when void_reason is null then null else '' end"),
            'contact_id' => DB::raw('case when exists (select from due_payments p where p.transaction_id = transactions.id) then contact_id end'),
        ]);
        $accounts()->whereNotExists(fn (Builder $entry) => $entry->from('transactions')->whereColumn('transactions.account_id', 'accounts.id'))->delete();
        $accounts()->update([
            'name' => '-', 'branch_id' => null, 'institution' => null, 'last_four' => null, 'is_archived' => true, 'include_in_safe_to_spend' => false,
            'opening_balance_amount' => 0,
            // The nightly check wants every balance to be the sum of what is posted.
            'current_balance_amount' => DB::raw("(select coalesce(sum(case t.direction when 'in' then t.amount else -t.amount end), 0) from transactions t where t.account_id = accounts.id and t.status = 'posted')"),
        ]);
    }

    /**
     * One day of a shared item can have been paid from here, and that transaction is kept. Nothing else holds on to one.
     *
     * @param  Closure(): Builder  $entries
     */
    private function repeating(string $workspaceId, string $userId, Closure $entries): void
    {
        $days = fn (): Builder => DB::table('scheduled_occurrences')->where('scheduled_occurrences.workspace_id', $workspaceId);
        $ofItems = fn (Closure $which): Builder => $days()->whereIn('scheduled_item_id', $which(DB::table('scheduled_items')->where('workspace_id', $workspaceId))->select('id'));

        // From when a shared item was still private, and of items that are gone.
        $days()->where('owner_user_id', $userId)->delete();
        $ofItems(fn (Builder $items) => $items->whereNotNull('deleted_at'))->whereIn('transaction_id', $entries()->select('transactions.id'))->delete();
        // It was not confirmed yet, and now nobody could: the others decide about the day again.
        $days()->where('status', 'open')->whereIn('transaction_id', $entries()->select('transactions.id'))->update(['transaction_id' => null, 'needs_person' => true]);
        $theirs = DB::table('scheduled_items')->where('workspace_id', $workspaceId)->where('owner_user_id', $userId);
        // From when it was still shared.
        DB::table('asset_reminders')->where('workspace_id', $workspaceId)->whereIn('scheduled_item_id', $theirs->clone()->select('id'))->update(['scheduled_item_id' => null]);
        $theirs->delete();
    }

    /**
     * An expense that was split goes with its split. What the others owe is everybody's and stays, as a due that no record made:
     * members can change and delete it now, which only the split could.
     *
     * @param  Closure(): Builder  $entries
     */
    private function shared(string $workspaceId, Closure $entries): void
    {
        $splits = fn (): Builder => DB::table('shared_expenses')->where('shared_expenses.workspace_id', $workspaceId)->whereIn('transaction_id', $entries()->select('transactions.id'));
        DB::table('dues')->where('workspace_id', $workspaceId)->where('origin_type', 'shared_expense')->whereIn('origin_id', $splits()->select('shared_expenses.id'))
            ->update(['origin_type' => null, 'origin_id' => null]);
        // Its shares go along.
        $splits()->delete();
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
