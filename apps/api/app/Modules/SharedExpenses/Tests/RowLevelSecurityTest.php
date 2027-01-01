<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

// The safety net under the application scope, as in Projects.
beforeEach(function () {
    [$this->first, $this->second] = [Tenants::workspace(attributes: ['base_currency' => 'EGP']), Tenants::workspace()];
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'people_ledger');
        Features::enable($workspace, 'shared_expenses');
        splitOf($workspace, Accounts::make($workspace, [], 100000), contactOf($workspace));
    }
    $this->context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
});

it('shows and changes only the rows of the bound workspace', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        $row = (array) DB::table($table)->first();
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->update(['updated_at' => now()]))->toBe(0)
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id])))
            ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('42501'));
    });
})->with(['shared_expenses', 'shared_expense_shares']);

it('points at nothing of another workspace, whatever the code says', function (string $table, string $column, string $target) {
    $theirs = $this->context->runAs($this->second, function () use ($target) {
        // Free again, or it would be refused because it is taken.
        DB::table('shared_expense_shares')->delete();
        if ($target !== 'shared_expenses') {
            DB::table('shared_expenses')->delete();
        }

        return DB::table($target)->value('id');
    });

    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table($table)->whereNotNull($column)->update([$column => $theirs])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503')));
})->with([['shared_expenses', 'transaction_id', 'transactions'], ['shared_expense_shares', 'contact_id', 'contacts'], ['shared_expense_shares', 'due_id', 'dues'], ['shared_expense_shares', 'shared_expense_id', 'shared_expenses']]);

it('works as the role the application has in production', function () {
    $client = fn () => Tenants::as($this, $this->first->owner, $this->first);
    $account = $client()->getJson('/api/v1/accounts')->json('data.0.id');
    $share = ['contact_id' => $client()->getJson('/api/v1/contacts')->json('data.0.id')];
    $id = $client()->postJson('/api/v1/shared-expenses', ['title' => 'x', 'account_id' => $account, 'amount' => money(100), 'split_method' => 'equal', 'shares' => [[], $share]])->assertCreated()->json('data.id');
    $client()->patchJson("/api/v1/shared-expenses/{$id}", ['split_method' => 'equal', 'shares' => [$share]])->assertOk();
    $client()->getJson('/api/v1/shared-expenses')->assertOk()->assertJsonCount(2, 'data');
    $client()->deleteJson("/api/v1/shared-expenses/{$id}")->assertNoContent();
});
