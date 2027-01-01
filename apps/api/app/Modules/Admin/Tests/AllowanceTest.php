<?php

use App\Modules\Admin\Actions\GiveAllowance;
use App\Modules\Admin\Actions\RemoveAllowance;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Models\WorkspaceAllowance;
use App\Modules\Entitlements\Support\Metrics;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    // Noon in Cairo.
    $this->travelTo('2026-12-31 10:00:00');
    $this->studio = Tenants::workspace(User::factory()->create(['name' => 'Omar']), ['name' => 'Omar freelance', 'timezone' => 'Africa/Cairo']);
    $this->url = fn (string $metric = 'ai_credits', ?Workspace $workspace = null) => '/api/v1/admin/workspaces/'.($workspace ?? $this->studio)->id.'/allowances/'.$metric;
    $this->give = fn (array $data = [], string $metric = 'ai_credits') => panel()->putJson(($this->url)($metric), ['amount' => 150, 'until' => '2027-01-31', 'reason' => 'Testing for us', ...$data]);
    $this->usage = fn (string $metric = 'ai_credits', ?Workspace $workspace = null) => collect(panel()->getJson('/api/v1/admin/workspaces/'.($workspace ?? $this->studio)->id)->assertOk()->assertContract()->json('data.usage'))->firstWhere('metric', $metric);
    $this->use = fn (int $amount, ?Workspace $workspace = null) => Tenants::within($workspace ?? $this->studio, fn () => app(Quota::class)->consume('ai_credits', $amount));
    $this->refused = fn (ApiException $e) => expect($e->errorCode)->toBe('quota_exceeded');
});

it('gives a workspace more than its plan, changes it and takes it back', function () {
    $admin = asSuperAdmin();
    expect(($this->usage)())->toMatchArray(['limit' => 100, 'plan_limit' => 100, 'allowance' => null]);

    $given = ($this->give)()->assertOk()->assertContract();
    $by = ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email];
    expect(collect($given->json('data.usage'))->firstWhere('metric', 'ai_credits'))->toBe(($this->usage)())->toMatchArray([
        'limit' => 250, 'plan_limit' => 100, 'allowance' => ['amount' => 150, 'until' => '2027-01-31', 'reason' => 'Testing for us', 'given_by' => $by, 'given_at' => '2026-12-31T10:00:00Z'],
    ]);
    expect(lastAudit('workspace.allowance_given'))->toMatchArray(['subject_id' => $this->studio->id, 'subject_label' => 'Omar freelance'])
        ->and(lastAudit('workspace.allowance_given')->changes)->toEqual(['metric' => 'ai_credits', 'amount' => 150, 'until' => '2027-01-31', 'reason' => 'Testing for us']);

    // Giving again replaces it. The same again is given again.
    ($this->give)(['amount' => 20, 'until' => null])->assertOk();
    $this->travel(1)->minutes();
    ($this->give)(['amount' => 20, 'until' => null])->assertOk();
    expect(($this->usage)())->toMatchArray(['limit' => 120])->and(($this->usage)()['allowance'])->toMatchArray(['until' => null, 'given_at' => '2026-12-31T10:01:00Z'])
        ->and(Tenants::within($this->studio, fn () => WorkspaceAllowance::query()->count()))->toBe(1);

    // On top of whichever plan, and of nothing where the plan has no limit.
    Features::plan($this->studio, limits: ['ai_credits' => 1000]);
    expect(($this->usage)())->toMatchArray(['limit' => 1020, 'plan_limit' => 1000]);
    Features::plan($this->studio);
    expect(($this->usage)())->toMatchArray(['limit' => null, 'plan_limit' => null]);

    panel()->deleteJson(($this->url)())->assertOk()->assertContract();
    expect(lastAudit('workspace.allowance_removed')->changes)->toEqual(['metric' => 'ai_credits', 'amount' => 20, 'until' => null])->and(($this->usage)()['allowance'])->toBeNull();
    panel()->deleteJson(($this->url)())->assertApiError(404, 'not_found')->assertContract();
    // Only the panel says that anything happened.
    expect(array_column(activityOf($this->studio), 1))->not->toContain($admin->id);
});

it('refuses what makes no sense', function () {
    asSuperAdmin();
    foreach ([['amount' => 0], ['amount' => -1], ['amount' => 1.5], ['amount' => 'many'], ['amount' => null], ['amount' => [1]], ['amount' => 10 ** 15 + 1]] as $data) {
        ($this->give)($data)->assertValidationFailed(['amount'])->assertContract();
    }
    foreach (['2026-12-30', '31/12/2026', '2026-02-30', 'soon', ['2027-01-01'], 20270101] as $until) {
        ($this->give)(['until' => $until])->assertValidationFailed(['until'])->assertContract();
    }
    foreach (['', '  ', null, str_repeat('x', 201), ['x'], "a\0b", "Two\nlines", "a\tb"] as $reason) {
        ($this->give)(['reason' => $reason])->assertValidationFailed(['reason']);
    }
    panel()->putJson(($this->url)(), ['amount' => 5, 'reason' => 'x'])->assertValidationFailed(['until']);

    foreach (['webhook_events', 'api_requests', 'nothing'] as $metric) {
        ($this->give)(metric: $metric)->assertApiError(422, 'metric_not_limited')->assertContract()->assertJsonPath('error.details.metric', $metric);
    }
    Features::plan($this->studio, limits: ['ai_credits' => null]);
    ($this->give)()->assertApiError(422, 'metric_not_limited');
    panel()->deleteJson(($this->url)('nothing'))->assertApiError(404, 'not_found');
    panel()->putJson('/api/v1/admin/workspaces/01jabcdefghjkmnpqrstvwxyz0/allowances/ai_credits', ['amount' => 1, 'until' => null, 'reason' => 'x'])->assertApiError(404, 'not_found')->assertContract();
    expect(AdminAuditLog::query()->where('action', 'like', 'workspace.allowance%')->count())->toBe(0);
});

it('names every metric whose limit something checks', function () {
    $used = [];
    foreach (glob(app_path('Modules/*/{Actions,Support,Jobs,Listeners}/*.php'), GLOB_BRACE) ?: [] as $file) {
        preg_match_all("/quota->(?:consume|ensureRoom)\((?:'([a-z_]+)'|self::METRIC)/", (string) file_get_contents($file), $found);
        $used = [...$used, ...array_map(fn (string $metric) => $metric === '' ? 'members' : $metric, $found[1])];
    }
    expect(array_values(array_unique($used)))->toEqualCanonicalizing(Metrics::CHECKED);
});

it('lets the workspace use what was given, until the last day is over where it is', function () {
    $newYork = Tenants::workspace(null, ['timezone' => 'America/New_York']);
    $admin = superAdmin();
    foreach ([$this->studio, $newYork] as $workspace) {
        Features::plan($workspace, limits: ['ai_credits' => 10, 'members' => 1]);
        app(GiveAllowance::class)->handle($admin, $workspace, 'ai_credits', 5, '2026-12-31', 'x');
        app(GiveAllowance::class)->handle($admin, $workspace, 'members', 1, '2026-12-31', 'x');
    }
    $limits = fn (Workspace $workspace): array => array_map(
        fn (string $metric) => Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/me/capabilities')->assertOk()->assertContract()->json("limits.{$metric}.limit"), ['ai_credits', 'members']);
    $invite = fn (string $email) => Tenants::as($this, $this->studio->owner, $this->studio)->postJson('/api/v1/members/invite', ['email' => $email, 'role_id' => Role::system(Role::MEMBER)->id]);

    ($this->use)(12);
    expect(fn () => ($this->use)(4))->toThrow($this->refused)->and($limits($this->studio))->toBe([15, 2]);
    ($this->use)(3);
    expect(fn () => ($this->use)(1))->toThrow($this->refused);
    $invite('one@example.com')->assertCreated();
    $invite('two@example.com')->assertApiError(429, 'quota_exceeded');

    // The last minute of the year in Cairo, then the first of the next one, which is still the last day in New York.
    $this->travelTo('2026-12-31 21:59:00');
    expect($limits($this->studio))->toBe([15, 2]);
    $this->travelTo('2026-12-31 22:00:00');
    expect($limits($this->studio))->toBe([10, 1])->and($limits($newYork))->toBe([15, 2]);
    ($this->use)(10);
    expect(fn () => ($this->use)(1))->toThrow($this->refused);
    ($this->use)(15, $newYork);

    asSuperAdmin();
    expect(($this->usage)()['allowance'])->toBeNull()->and(($this->usage)(workspace: $newYork)['allowance']['amount'])->toBe(5);
});

it('tells members the higher limit and nothing about why', function () {
    $admin = superAdmin(User::factory()->create(['name' => 'Hidden Admin']));
    $viewer = Tenants::member($this->studio, Role::VIEWER);
    app(GiveAllowance::class)->handle($admin, $this->studio, 'ai_credits', 150, '2027-01-31', 'secret-reason');
    foreach ([$this->studio->owner, $viewer] as $user) {
        $answers = '';
        foreach (['usage', 'me/capabilities', 'modules', 'me/ai', 'me/workspaces', 'workspaces/'.$this->studio->id] as $path) {
            $answers .= Tenants::as($this, $user, $this->studio)->getJson('/api/v1/'.$path)->assertOk()->assertContract()->getContent();
        }
        expect($answers)->toContain('"limit":250')->not->toContain('secret-reason')->not->toContain('Hidden Admin')->not->toContain($admin->id)->not->toContain('allowance')->not->toContain('plan_limit')->not->toContain('2027-01-31');
        Tenants::as($this, $user, $this->studio)->putJson(($this->url)(), ['amount' => 1, 'until' => null, 'reason' => 'x'])->assertApiError(403, 'admin_forbidden');
    }
});

it('works as the role the application has in production, in the right workspace only', function () {
    $other = Tenants::workspace();
    asSuperAdmin();
    RestrictedDatabaseRole::assume();
    ($this->give)()->assertOk();
    expect(($this->usage)()['limit'])->toBe(250)->and(($this->usage)(workspace: $other)['limit'])->toBe(100);
    ($this->use)(250);
    expect(fn () => ($this->use)(101, $other))->toThrow($this->refused);
    panel()->deleteJson(($this->url)())->assertOk();
    panel()->deleteJson(($this->url)(workspace: $other))->assertApiError(404, 'not_found');
});

it('says the raised limit in what Claude cost too', function () {
    config(['services.anthropic.key' => 'test-key']);
    DB::table('ai_jobs')->insert(['id' => '01jabcdefghjkmnpqrstvwxyz0', 'user_id' => $this->studio->owner_id, 'workspace_id' => $this->studio->id, 'kind' => 'assistant', 'status' => 'done', 'model' => 'claude-opus-5-6', 'cost_micros' => 1, 'created_at' => now()]);
    asSuperAdmin();
    ($this->give)()->assertOk();
    expect(panel()->getJson('/api/v1/admin/ai')->assertOk()->assertContract()->json('data.workspaces.0.limit'))->toBe(250);
});

it('lets only one of two through at the raised limit', function () {
    // Two real connections see only what is committed.
    DB::rollBack();
    $workspace = Tenants::workspace();
    $admin = User::factory()->create();
    try {
        app(GiveAllowance::class)->handle($admin, $workspace, 'ai_credits', 5, null, 'x');
        ($this->use)(104, $workspace);
        $period = Tenants::within($workspace, fn () => UsageCounter::query()->sole()->period);
        // Another message takes the last credit and is not finished yet.
        $other = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $workspace->id, $period])])->start([PHP_BINARY, '-r', <<<'PHP'
            [$db, $workspace, $period] = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->prepare("select set_config('app.workspace_id', ?, false)")->execute([$workspace]);
            $pdo->beginTransaction();
            $pdo->prepare("update usage_counters set value = value + 1 where workspace_id = ? and metric = 'ai_credits' and period = ? and value + 1 <= 105")->execute([$workspace, $period]);
            echo 'held';
            usleep(500_000);
            $pdo->commit();
            PHP]);
        $other->waitUntil(fn (string $type, string $output) => $output === 'held');

        expect(fn () => ($this->use)(1, $workspace))->toThrow($this->refused)->and($other->wait()->errorOutput())->toBe('')
            ->and(Tenants::within($workspace, fn () => UsageCounter::query()->sole()->value))->toBe(105);
    } finally {
        DB::table('workspaces')->whereIn('id', [$workspace->id, $this->studio->id])->delete();
        DB::table('admin_audit_log')->where('admin_id', $admin->id)->delete();
        DB::table('users')->whereIn('id', [$workspace->owner_id, $this->studio->owner_id, $admin->id])->delete();
    }
});

it('takes turns with an admin who gives more at the same moment', function () {
    DB::rollBack();
    $workspace = Tenants::workspace();
    $admin = User::factory()->create();
    try {
        app(GiveAllowance::class)->handle($admin, $workspace, 'ai_credits', 5, null, 'x');
        // As GiveAllowance does it, and not finished yet.
        $other = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $workspace->id])])->start([PHP_BINARY, '-r', <<<'PHP'
            [$db, $workspace] = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->prepare("select set_config('app.workspace_id', ?, false)")->execute([$workspace]);
            $pdo->beginTransaction();
            $pdo->prepare('select id from workspaces where id = ? for update')->execute([$workspace]);
            echo 'held';
            usleep(500_000);
            $changed = $pdo->prepare('update workspace_allowances set amount = 7 where workspace_id = ?');
            $changed->execute([$workspace]);
            $pdo->commit();
            echo $changed->rowCount();
            PHP]);
        $other->waitUntil(fn (string $type, string $output) => $output === 'held');

        app(RemoveAllowance::class)->handle($admin, $workspace, 'ai_credits');
        expect($other->wait()->output())->toBe('held1')->and(lastAudit('workspace.allowance_removed')->changes['amount'])->toBe(7);
    } finally {
        DB::table('workspaces')->where('id', $workspace->id)->delete();
        DB::table('admin_audit_log')->where('admin_id', $admin->id)->delete();
        DB::table('users')->whereIn('id', [$workspace->owner_id, $admin->id])->delete();
    }
});

it('keeps the limits of a plan small enough to add to', function () {
    asSuperAdmin();
    $plan = Plan::default();
    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['limits' => ['ai_credits' => Plan::HIGHEST_LIMIT + 1]])->assertValidationFailed(['limits.ai_credits'])->assertContract();
    panel()->patchJson('/api/v1/admin/plans/'.$plan->id, ['limits' => ['ai_credits' => Plan::HIGHEST_LIMIT]])->assertOk();
    ($this->give)(['amount' => Plan::HIGHEST_LIMIT])->assertOk();
    expect(($this->usage)()['limit'])->toBe(2 * Plan::HIGHEST_LIMIT);
    panel()->getJson('/api/v1/admin/workspaces?filter[near_limit]=1')->assertOk();
});
