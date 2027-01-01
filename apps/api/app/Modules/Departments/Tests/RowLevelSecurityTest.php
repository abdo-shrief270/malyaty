<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Branches/Tests/Helpers.php';

// The safety net under the application scope, for branches and departments: raw queries, as code that forgot the scope would make them.
beforeEach(function () {
    $make = fn () => Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP']);
    [$this->first, $this->second] = [$make(), $make()];
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'branches', 'departments');
        companyBranch($workspace);
        companyDepartment($workspace);
        $this->accounts[$workspace->id] = ($account = Accounts::make($workspace))->id;
        Transactions::expense($workspace, $account);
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
})->with(['branches', 'departments']);

it('points at nothing of another workspace, whatever the code says', function (string $table, string $column, string $target) {
    $theirs = $this->context->runAs($this->second, fn () => DB::table($target)->value('id'));

    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table($table)->update([$column => $theirs])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503')));
})->with([
    ['accounts', 'branch_id', 'branches'], ['transactions', 'branch_id', 'branches'], ['transaction_lines', 'department_id', 'departments'], ['departments', 'parent_id', 'departments'],
]);

it('works as the role the application has in production', function () {
    $client = Tenants::as($this, $this->first->owner, $this->first);
    $account = $this->accounts[$this->first->id];
    $branch = $client->postJson('/api/v1/branches', ['name' => 'X'])->assertCreated()->json('data.id');
    $client->putJson("/api/v1/branches/{$branch}/accounts", ['account_ids' => [$account]])->assertOk()->assertJsonCount(1, 'data.accounts');
    $department = $client->postJson('/api/v1/departments', ['name' => 'X'])->assertCreated()->json('data.id');
    $part = $client->postJson('/api/v1/departments', ['name' => 'Y', 'parent_id' => $department])->assertCreated()->json('data.id');
    $client->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $account, 'amount' => money(5), 'branch_id' => $branch, 'lines' => [['department_id' => $part]]])->assertCreated();
    $client->getJson('/api/v1/branches/summary')->assertOk()->assertJsonPath('data.branches.1.flow.out.amount', 5);
    $client->getJson('/api/v1/departments/summary')->assertOk()->assertJsonPath('data.departments.0.amount.amount', 5)->assertJsonPath('data.departments.0.own_amount.amount', 0);
    $client->deleteJson("/api/v1/branches/{$branch}")->assertApiError(409, 'branch_in_use');
    $client->deleteJson("/api/v1/departments/{$part}")->assertApiError(409, 'department_in_use');
    $client->patchJson("/api/v1/departments/{$department}", ['is_archived' => true])->assertOk();
    $client->patchJson("/api/v1/branches/{$branch}", ['is_archived' => true])->assertOk();
});
