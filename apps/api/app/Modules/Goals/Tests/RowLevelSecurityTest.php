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

// The safety net under the application scope, and the module as the role the application has in production.
beforeEach(function () {
    [$this->first, $this->second] = [Tenants::workspace(attributes: ['base_currency' => 'EGP']), Tenants::workspace(attributes: ['base_currency' => 'EGP'])];
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'goals');
        putAside($workspace, goalOf($workspace), 5, Transactions::income($workspace, Accounts::make($workspace), 100));
    }
    $this->context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
});

it('shows and changes only the rows of the bound workspace', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        $violates = fn (QueryException $e) => expect($e->getCode())->toBe('42501');
        $row = array_diff_key((array) DB::table($table)->first(), ['sort_key' => 1]);
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->update(['updated_at' => now()]))->toBe(0)
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id])))->toThrow($violates);
    });
})->with(['savings_goals', 'goal_contributions']);

it('points at nothing of another workspace, whatever the code says', function (string $column, string $target) {
    $theirs = $this->context->runAs($this->second, fn () => DB::table($target)->value('id'));
    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table('goal_contributions')->update([$column => $theirs])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503')));
})->with([['goal_id', 'savings_goals'], ['transaction_id', 'transactions']]);

it('works as the role the application has in production', function () {
    $client = fn () => Tenants::as($this, $this->first->owner, $this->first);
    $id = $client()->postJson('/api/v1/goals', ['name' => 'X', 'target' => money(5)])->assertCreated()->json('data.id');
    $contribution = $client()->withHeader('Idempotency-Key', 'a')->postJson("/api/v1/goals/{$id}/contributions", ['amount' => money(5)])->assertCreated()->assertJsonPath('meta.goal.status', 'reached')->json('data.id');
    $client()->getJson('/api/v1/goals')->assertOk()->assertJsonCount(2, 'data');
    $client()->deleteJson("/api/v1/goals/{$id}/contributions/{$contribution}")->assertNoContent();
    $client()->deleteJson("/api/v1/goals/{$id}")->assertNoContent();
});
