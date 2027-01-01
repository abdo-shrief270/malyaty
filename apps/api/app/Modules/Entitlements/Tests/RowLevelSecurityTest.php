<?php

use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\WorkspaceAllowance;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

// The safety net under the application scope (docs/01-architecture.md §2): raw queries, as code that forgot the
// scope would write them, run as a plain database role. Row-level security never applies to a superuser.
beforeEach(function () {
    registerFixtureModules();
    $this->first = Tenants::workspace();
    $this->second = Tenants::workspace();
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'fx_ledger');
        Tenants::within($workspace, fn () => app(Quota::class)->consume('ai_credits'));
        Tenants::within($workspace, fn () => WorkspaceAllowance::query()->create(['metric' => 'ai_credits', 'amount' => 5, 'reason' => 'Asked for it']));
        Tenants::as($this, $workspace->owner, $workspace)->putJson('/api/v1/me/ui-prefs', ['nav_order' => ['home']])->assertOk();
    }
    $this->context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
});

it('has row-level security forced on every tenant table', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
})->with(['workspace_subscriptions', 'usage_counters', 'workspace_modules', 'user_ui_prefs', 'workspace_allowances']);

it('shows a workspace only its own rows', function (string $table) {
    expect(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id]);
    });
    $this->context->runAs($this->second, function () use ($table) {
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->second->id]);
    });

    expect(DB::table($table)->count())->toBe(0);
})->with(['workspace_subscriptions', 'usage_counters', 'workspace_modules', 'user_ui_prefs', 'workspace_allowances']);

it('refuses raw writes into another workspace', function () {
    $this->context->runAs($this->first, function () {
        // Giving yourself usage on somebody else's bill, or switching their modules.
        expect(DB::table('usage_counters')->where('workspace_id', $this->second->id)->update(['value' => 0]))->toBe(0)
            ->and(DB::table('workspace_modules')->where('workspace_id', $this->second->id)->update(['enabled' => false]))->toBe(0)
            ->and(DB::table('workspace_subscriptions')->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(DB::table('user_ui_prefs')->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(DB::table('workspace_allowances')->where('workspace_id', $this->second->id)->update(['amount' => 1]))->toBe(0)
            ->and(DB::table('workspace_allowances')->where('workspace_id', $this->second->id)->delete())->toBe(0);

        expect(fn () => DB::transaction(fn () => DB::table('workspace_modules')->insert([
            'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id, 'module_key' => 'fx_projects',
            'enabled' => true, 'enabled_via' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ])))->toThrow(QueryException::class);
    });

    $this->context->runAs($this->second, function () {
        expect(DB::table('usage_counters')->sole()->value)->toBe(1)
            ->and(DB::table('workspace_modules')->where('enabled', true)->count())->toBe(1)
            ->and(DB::table('workspace_subscriptions')->count())->toBe(1)
            ->and(DB::table('user_ui_prefs')->count())->toBe(1)
            ->and(DB::table('workspace_allowances')->sole()->amount)->toBe(5);
    });
});

it('lets every workspace read the plans, which belong to none', function () {
    expect(DB::table('plans')->count())->toBe(1);

    $this->context->runAs($this->first, fn () => expect(Plan::default()->key)->toBe('free'));
});
