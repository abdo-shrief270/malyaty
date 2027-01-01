<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Admin\Actions\GiveAllowance;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Support\PlanQuota;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    // January has begun in Cairo, and not in New York.
    $this->travelTo('2026-12-31 22:30:00');
    $this->workspace = fn (string $name, string $timezone = 'Africa/Cairo') => Tenants::workspace(null, ['name' => $name, 'timezone' => $timezone]);
    $this->used = fn (Workspace $workspace, string $metric, string $period, int $value) => Tenants::within($workspace, fn () => UsageCounter::query()->create(['metric' => $metric, 'period' => $period, 'value' => $value]));
    $this->names = fn (string $query = 'filter[near_limit]=1') => panel()->getJson('/api/v1/admin/workspaces?sort=name&'.$query)->assertOk()->assertContract()->json('data.*.name');
    $this->counts = fn () => panel()->getJson('/api/v1/admin/workspaces/near-limit')->assertOk()->assertContract()->json('data');
});

it('finds the workspaces that used most of a limit in their running period', function () {
    asSuperAdmin();
    expect(($this->counts)())->toBe(['workspaces' => 0, 'metrics' => []])->and(($this->names)())->toBe([]);

    $cases = [
        'A at 85' => fn ($w) => ($this->used)($w, 'ai_credits', '2027-01', 85),
        'B at 84' => fn ($w) => ($this->used)($w, 'ai_credits', '2027-01', 84),
        'C last month' => fn ($w) => ($this->used)($w, 'ai_credits', '2026-12', 100),
        'D files and Claude' => function ($w) {
            ($this->used)($w, 'storage_bytes', 'total', 1_000_000_000);
            ($this->used)($w, 'ai_credits', '2027-01', 100);
        },
        'E requests today' => fn ($w) => ($this->used)($w, 'api_requests', '2027-01-01', 990),
        'F requests yesterday' => fn ($w) => ($this->used)($w, 'api_requests', '2026-12-31', 990),
        'G got more' => function ($w) {
            ($this->used)($w, 'ai_credits', '2027-01', 90);
            app(GiveAllowance::class)->handle(superAdmin(), $w, 'ai_credits', 50, '2027-01-01', 'x');
        },
        'H got more and used it' => function ($w) {
            ($this->used)($w, 'ai_credits', '2027-01', 130);
            app(GiveAllowance::class)->handle(superAdmin(), $w, 'ai_credits', 50, null, 'x');
        },
        'I closed' => function ($w) {
            ($this->used)($w, 'ai_credits', '2027-01', 100);
            $w->delete();
        },
        'J no limits' => function ($w) {
            ($this->used)($w, 'ai_credits', '2027-01', 5000);
            Features::plan($w);
        },
        'K not limited' => function ($w) {
            ($this->used)($w, 'ai_credits', '2027-01', 5000);
            Features::plan($w, limits: ['ai_credits' => null, 'storage_bytes' => 0]);
        },
        // An invitation holds a seat, as the plan counts them.
        'L three of four' => function ($w) {
            Features::plan($w, limits: ['members' => 4]);
            Tenants::member($w);
            Tenants::as($this, $w->owner, $w)->postJson('/api/v1/members/invite', ['email' => 'l@example.com', 'role_id' => Role::system(Role::VIEWER)->id])->assertCreated();
        },
        'M three of three' => function ($w) {
            Tenants::member($w);
            Tenants::as($this, $w->owner, $w)->postJson('/api/v1/members/invite', ['email' => 'm@example.com', 'role_id' => Role::system(Role::VIEWER)->id])->assertCreated();
            Features::plan($w, limits: ['members' => 3]);
        },
    ];
    $made = [];
    foreach ($cases as $name => $case) {
        $case($made[$name] = ($this->workspace)($name));
    }
    $made['N New York'] = ($this->workspace)('N New York', 'America/New_York');
    ($this->used)($made['N New York'], 'ai_credits', '2026-12', 100);

    asSuperAdmin();
    $near = ['A at 85', 'D files and Claude', 'E requests today', 'H got more and used it', 'M three of three', 'N New York'];
    expect(($this->names)())->toBe($near)
        ->and(($this->counts)())->toBe(['workspaces' => 6, 'metrics' => [
            ['metric' => 'ai_credits', 'workspaces' => 4], ['metric' => 'api_requests', 'workspaces' => 1], ['metric' => 'storage_bytes', 'workspaces' => 1], ['metric' => 'members', 'workspaces' => 1],
        ]])
        ->and(($this->names)('filter[near_limit]=0&filter[closed]=0'))->toBe(['B at 84', 'C last month', 'F requests yesterday', 'G got more', 'J no limits', 'K not limited', 'L three of four'])
        ->and(($this->names)('filter[near_limit]=true&search=files'))->toBe(['D files and Claude']);

    // The list says which limits, and only when it was asked for those.
    $limits = fn (string $query) => array_column(panel()->getJson('/api/v1/admin/workspaces?sort=name&'.$query)->assertOk()->assertContract()->json('data'), 'near_limits', 'name');
    expect($limits('filter[near_limit]=1'))->toBe(['A at 85' => ['ai_credits'], 'D files and Claude' => ['ai_credits', 'storage_bytes'], 'E requests today' => ['api_requests'],
        'H got more and used it' => ['ai_credits'], 'M three of three' => ['members'], 'N New York' => ['ai_credits']])
        ->and(array_unique($limits('filter[near_limit]=0'), SORT_REGULAR))->toBe(['B at 84' => null])->and($limits('search=A+at+85'))->toBe(['A at 85' => null]);

    // It says in SQL what each workspace says of itself.
    $itself = array_keys(array_filter($made, fn (Workspace $workspace) => ! $workspace->refresh()->trashed() && array_any(Tenants::within($workspace, fn () => app(PlanQuota::class)->usage()),
        fn (array $usage) => $usage['limit'] !== null && $usage['used'] > 0 && $usage['used'] >= 0.85 * $usage['limit'])));
    expect($itself)->toBe($near);

    // An allowance that is over tomorrow makes one more.
    $this->travelTo('2027-01-01 22:30:00');
    expect(($this->names)())->toContain('G got more')->not->toContain('E requests today');
});

it('refuses a forged filter and pages through the rest', function () {
    asSuperAdmin();
    foreach (range(1, 3) as $i) {
        ($this->used)(($this->workspace)('Near '.$i), 'ai_credits', '2027-01', 100);
    }
    foreach (['maybe', '2', '%FF'] as $value) {
        panel()->getJson('/api/v1/admin/workspaces?filter[near_limit]='.$value)->assertStatus(422)->assertContract();
    }
    panel()->getJson('/api/v1/admin/workspaces?filter[near_limit][]=1')->assertValidationFailed(['filter.near_limit']);
    $first = panel()->getJson('/api/v1/admin/workspaces?filter[near_limit]=1&sort=name&limit=2')->assertOk()->assertContract();
    expect($first->json('data.*.name'))->toBe(['Near 1', 'Near 2'])
        ->and(($this->names)('filter[near_limit]=1&limit=2&cursor='.$first->json('meta.next_cursor')))->toBe(['Near 3']);
});

it('shows no money and no names of accounts', function () {
    $workspace = ($this->workspace)('Shop');
    Accounts::make($workspace, ['name' => 'secret-account'], 987654321);
    ($this->used)($workspace, 'ai_credits', '2027-01', 100);
    asSuperAdmin();
    $answers = '';
    foreach (['workspaces?filter[near_limit]=1', 'workspaces/near-limit', 'workspaces/'.$workspace->id, 'users/'.$workspace->owner_id, 'modules'] as $path) {
        $answers .= panel()->getJson('/api/v1/admin/'.$path)->assertOk()->getContent();
    }
    expect($answers)->toContain('Shop')->not->toContain('secret-account')->not->toContain('987654321');
});

/** As the role the application has in production, right after an import, when PostgreSQL still takes the tables for empty. */
it('answers in less than a second for 5,000 workspaces', function () {
    asSuperAdmin();
    $owner = superAdmin()->id;
    $import = function () use ($owner): void {
        DB::statement(<<<'SQL'
            insert into workspaces (id, type, name, owner_id, base_currency, country, timezone, locale, persona, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), 'personal', 'Many ' || n, ?, 'EGP', 'EG', (array['Africa/Cairo', 'Asia/Riyadh', 'America/New_York'])[1 + n % 3], 'ar', 'essentials', now(), now() from generate_series(1, 5000) n
            SQL, [$owner]);
        DB::statement(<<<'SQL'
            insert into workspace_subscriptions (id, workspace_id, plan_id, status, started_at)
            select w.id, w.id, (select id from plans where is_default), 'active', now() from workspaces w where w.name like 'Many %'
            SQL);
        DB::statement(<<<'SQL'
            insert into workspace_members (id, workspace_id, role_id, status, invited_email, created_at, updated_at)
            select lower('01J' || lpad((n * 10 + m)::text, 23, '0')), lower('01J' || lpad(n::text, 23, '0')), (select id from roles where key = 'member' and workspace_id is null), 'invited', m || '@many.test', now(), now()
            from generate_series(1, 5000) n cross join generate_series(1, 3) m
            SQL);
        DB::statement(<<<'SQL'
            insert into usage_counters (id, workspace_id, metric, period, value)
            select lower(right(md5(n || k.metric || k.period), 26)), lower('01J' || lpad(n::text, 23, '0')), k.metric, k.period, case when n % 10 = 0 then k.most else 1 end
            from generate_series(1, 5000) n cross join (values ('ai_credits', '2026-12', 90), ('ai_credits', '2027-01', 90), ('storage_bytes', 'total', 5), ('ai_credits', '2026-11', 100)) k (metric, period, most)
            SQL);
    };
    $all = fn (string $verb) => array_map(fn (string $table) => DB::statement("{$verb} {$table}"), ['workspaces', 'workspace_subscriptions', 'workspace_members', 'usage_counters']);
    DB::beginTransaction();
    $import();
    DB::rollBack();
    $all('analyze');
    $import();

    RestrictedDatabaseRole::assume();
    $times = [];
    foreach (['workspaces/near-limit', 'workspaces?filter[near_limit]=1', 'workspaces?filter[near_limit]=0&sort=name'] as $path) {
        $started = microtime(true);
        $answer = panel()->getJson('/api/v1/admin/'.$path)->assertOk();
        $times[$path] = (int) round((microtime(true) - $started) * 1000);
    }
    expect(($this->counts)())->toBe(['workspaces' => 500, 'metrics' => [['metric' => 'ai_credits', 'workspaces' => 500]]])
        ->and(array_filter($times, fn (int $milliseconds) => $milliseconds > 1000))->toBe([]);
});
