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
    goToMonth('2026-12');
    $this->client = fn ($workspace) => Tenants::as($this, $workspace->owner, $workspace);
    [$this->first, $this->second] = [Tenants::workspace(attributes: ['base_currency' => 'EGP']), Tenants::workspace(attributes: ['base_currency' => 'EGP'])];
    $this->fill = function ($workspace, $category, $account): void {
        planBy($workspace, 'envelope');
        ($this->client)($workspace)->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $category->id, 'amount' => money(100)]]])->assertOk();
        planBy($workspace, 'category_limit');
        ($this->client)($workspace)->putJson('/api/v1/budgets/category-limits', ['limits' => [['category_id' => $category->id, 'amount' => money(100)]]])->assertOk();
        Transactions::expense($workspace, $account, 90, ['lines' => [['category_id' => $category->id]]]);
    };
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'budgets');
        ($this->fill)($workspace, categoryOf($workspace), Accounts::make($workspace));
    }
    $this->context = app(WorkspaceContext::class);
});

it('shows and changes only the rows of the bound workspace', function (string $table) {
    RestrictedDatabaseRole::assume();
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        $violates = fn (QueryException $e) => expect($e->getCode())->toBe('42501');
        $row = (array) DB::table($table)->first();
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->update(['updated_at' => now()]))->toBe(0)
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id])))->toThrow($violates);
    });
})->with(['budget_mode_changes', 'budgets', 'budget_amounts', 'envelope_allocations', 'budget_alerts']);

it('works as the role the application has in production', function () {
    [$rent, $account] = [categoryOf($this->first, 'Rent'), Accounts::make($this->first)];
    RestrictedDatabaseRole::assume();
    ($this->fill)($this->first, $rent, $account);
    foreach (['budgets', 'budgets/status', 'dashboard?keys=budgets'] as $url) {
        ($this->client)($this->first)->getJson("/api/v1/{$url}")->assertOk();
    }
    expect(budgetStatus($this, $this->first)['budgets'][0]['thresholds_passed'])->toBe([80]);
});
