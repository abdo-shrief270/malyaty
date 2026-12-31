<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Testing\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    // A Thursday, 17:00 in Cairo.
    $this->travelTo(CarbonImmutable::parse('2026-12-31 15:00', 'UTC'));
    // The admin is a person too, from long ago.
    $this->admin = asSuperAdmin(joinedAt('2025-01-01 12:00'));
    DB::table('product_events')->delete();
    $this->growth = function (string $query = ''): array {
        Cache::flush();

        return panel()->getJson('/api/v1/admin/growth'.($query === '' ? '' : "?{$query}"))->assertOk()->assertContract()->json('data');
    };
    $this->count = fn (string $list, string $key, string $query = ''): ?int => collect(($this->growth)($query)[$list])->firstWhere('key', $key)[$list === 'steps' ? 'count' : 'people'] ?? null;
});

it('counts who is there, who is new and who joined on which day, in days of Cairo', function () {
    joinedAt('2026-12-31 00:10'); // still the 30th in UTC
    joinedAt('2026-12-30 23:50');
    joinedAt('2026-12-02 00:00')->delete(); // suspended: counted
    joinedAt('2026-12-01 23:59'); // the day before the range
    joinedAt('2026-11-02 00:00');
    joinedAt('2026-11-01 23:59');
    joinedAt('2026-12-20 10:00', ['purged_at' => now()])->delete();

    $growth = ($this->growth)();
    $signups = array_column($growth['signups'], 'count', 'date');
    expect($growth['users'])->toBe(['total' => 7, 'new' => 3, 'new_before' => 2])
        ->and(array_keys($signups))->toHaveCount(30)
        ->and([array_key_first($signups), array_key_last($signups)])->toBe(['2026-12-02', '2026-12-31'])
        ->and(array_filter($signups))->toBe(['2026-12-02' => 1, '2026-12-30' => 1, '2026-12-31' => 1]);

    expect(($this->growth)('days=7')['users'])->toBe(['total' => 7, 'new' => 2, 'new_before' => 0])
        ->and(($this->growth)('days=7')['signups'])->toHaveCount(7)
        ->and(($this->growth)('days=90')['users'])->toBe(['total' => 7, 'new' => 6, 'new_before' => 0])
        ->and(($this->growth)('days=90')['signups'])->toHaveCount(90);
});

it('counts who used it in the last seven days, and what', function () {
    [$mona, $karim, $sara, $gone] = [joinedAt('2026-06-01 12:00'), joinedAt('2026-06-01 12:00'), joinedAt('2026-06-01 12:00'), joinedAt('2026-06-01 12:00')];
    usedApp($mona, '2026-12-25', '2026-12-31');
    usedApp($karim, '2026-12-24');
    usedApp($gone, '2026-12-31');
    foreach ([[$mona, 'reports'], [$mona, 'transactions'], [$sara, 'transactions'], [$sara, 'accounts'], [$gone, 'invoicing'], [$mona, 'was_removed']] as [$user, $module]) {
        usedModule($user, $module, '2026-12-30');
    }
    // Again, in a workspace: the same person.
    usedModule($mona, 'transactions', '2026-12-31', Tenants::workspace($mona));
    usedModule($karim, 'reports', '2026-12-24');
    $gone->forceFill(['purged_at' => now()])->save();

    $growth = ($this->growth)('days=90');
    expect($growth['active'])->toBe(['week' => 1, 'share' => 25])
        ->and($growth['modules'])->toBe([['key' => 'transactions', 'people' => 2], ['key' => 'accounts', 'people' => 1], ['key' => 'reports', 'people' => 1]]);
});

it('counts how far the people of the range got', function () {
    $away = Tenants::workspace(joinedAt('2026-01-01 12:00'));
    $drawer = Accounts::make($away);
    joinedAt('2026-12-10 12:00', ['email_verified_at' => null]);
    // One who joined somebody else's workspace, and what they recorded there was cancelled.
    $joined = joinedAt('2026-12-10 23:30');
    Tenants::member($away, user: $joined);
    $entry = Transactions::expense($away, $drawer, as: $joined);
    Tenants::within($away, fn () => app(VoidTransaction::class)->handle($entry, 'A mistake'), as: $joined);
    usedApp($joined, '2026-12-10', '2026-12-17');
    // One with a workspace of their own and only a draft, who came back a day too early.
    $own = Tenants::workspace(joinedAt('2026-12-11 00:10'));
    Transactions::expense($own, Accounts::make($own), data: ['status' => 'draft']);
    usedApp($own->owner, '2026-12-17');
    // From before the range.
    Transactions::expense($away, $drawer);
    usedApp($away->owner, '2026-12-31');

    expect(($this->growth)()['steps'])->toBe([
        ['key' => 'signed_up', 'count' => 3],
        ['key' => 'email_confirmed', 'count' => 2],
        ['key' => 'workspace_ready', 'count' => 2],
        ['key' => 'first_transaction', 'count' => 1],
        ['key' => 'came_back', 'count' => 1],
    ]);
});

it('counts who comes back, week by week from Monday to Sunday', function () {
    // The last four weeks that are over begin on 30 November, 7, 14 and 21 December.
    $first = joinedAt('2026-11-30 00:00');
    $second = joinedAt('2026-12-06 23:59');
    usedApp($first, '2026-11-30', '2026-12-07', '2026-12-13', '2026-12-21', '2026-12-31');
    usedApp($second, '2026-12-14', '2026-12-20');
    joinedAt('2026-11-29 23:59');
    usedApp(joinedAt('2026-12-20 23:59'), '2026-12-21');
    usedApp(joinedAt('2026-12-28 00:00'), '2026-12-31');

    $retention = ($this->growth)()['retention'];
    expect($retention)->toBe([
        ['week_start' => '2026-11-30', 'people' => 2, 'after' => [1, 1, 1, null]],
        ['week_start' => '2026-12-07', 'people' => 0, 'after' => [0, 0, null, null]],
        ['week_start' => '2026-12-14', 'people' => 1, 'after' => [1, null, null, null]],
        ['week_start' => '2026-12-21', 'people' => 0, 'after' => [null, null, null, null]],
    ])->and(($this->growth)('days=7')['retention'])->toBe($retention);

    $quarter = ($this->growth)('days=90')['retention'];
    expect($quarter)->toHaveCount(12)->and($quarter[0]['week_start'])->toBe('2026-10-05')->and($quarter[7])->toBe(['week_start' => '2026-11-23', 'people' => 1, 'after' => [0, 0, 0, 0]])
        ->and(array_slice($quarter, 8))->toBe($retention);
});

it('tells everyday money and freelance work apart, everywhere in the answer', function () {
    foreach (['essentials' => 2, 'freelancer' => 1] as $persona => $people) {
        foreach (range(1, $people) as $ignored) {
            $workspace = Tenants::workspace(joinedAt('2026-12-22 12:00'), ['persona' => $persona]);
            Transactions::expense($workspace, Accounts::make($workspace));
            usedApp($workspace->owner, '2026-12-29', '2026-12-31');
            usedModule($workspace->owner, 'transactions', '2026-12-31', $workspace);
        }
    }
    // A closed workspace still says what they came for, and a member of one does not own it.
    $workspace->delete();
    Tenants::member($workspace, user: joinedAt('2026-12-22 12:00'));

    foreach (['personal' => 2, 'freelance' => 1] as $type => $people) {
        $growth = ($this->growth)("account_type={$type}");
        expect($growth['users'])->toBe(['total' => $people, 'new' => $people, 'new_before' => 0])
            ->and($growth['active'])->toBe(['week' => $people, 'share' => 100])
            ->and(array_sum(array_column($growth['signups'], 'count')))->toBe($people)
            ->and(array_column($growth['steps'], 'count'))->toBe([$people, $people, $people, $people, $people])
            ->and($growth['modules'])->toBe([['key' => 'transactions', 'people' => $people]])
            ->and($growth['retention'][3]['people'])->toBe($people);
    }
    expect(($this->growth)('account_type=all')['users'])->toBe(['total' => 5, 'new' => 4, 'new_before' => 0]);
});

it('answers with nobody there', function () {
    $growth = ($this->growth)('account_type=freelance&days=7');
    expect($growth['active'])->toBe(['week' => 0, 'share' => 0])->and($growth['modules'])->toBe([])->and(array_sum(array_column($growth['steps'], 'count')))->toBe(0);
});

it('keeps an answer for five minutes, each by its parameters', function () {
    $total = fn (string $query): int => panel()->getJson("/api/v1/admin/growth?{$query}")->json('data.users.total');
    expect($total('days=30'))->toBe(1);
    User::factory()->create();
    expect($total('days=30&account_type=all'))->toBe(1)->and($total('days=7'))->toBe(2)->and($total('account_type=personal'))->toBe(0);
    $this->travel(301)->seconds();
    expect($total('days=30'))->toBe(2);
});

it('refuses other parameters', function (string $query, string $field) {
    panel()->getJson("/api/v1/admin/growth?{$query}")->assertValidationFailed([$field])->assertContract();
})->with([['days=31', 'days'], ['days=', 'days'], ['days[]=7', 'days'], ['days=7 days', 'days'], ['account_type=business', 'account_type'], ['account_type[]=all', 'account_type'], ['account_type=%FF', 'account_type']]);

it('is a part of the panel', function () {
    expect(panel()->getJson('/api/v1/admin/session')->assertOk()->assertContract()->json('data.sections.0'))->toBe('growth');
});

/** As the role the application has in production, right after an import, when PostgreSQL still takes the tables for empty. */
it('answers quickly over 50,000 transactions of 2,000 people', function () {
    $workspace = Tenants::workspace();
    $account = Accounts::make($workspace);
    $import = function () use ($workspace, $account): void {
        DB::statement(<<<'SQL'
            insert into users (id, name, email, password, locale, display_currency, timezone, email_verified_at, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), 'Somebody', n || '@many.test', 'x', 'ar', 'EGP', 'Africa/Cairo', now(), now() - n * interval '1 hour', now() from generate_series(1, 2000) n
            SQL);
        Tenants::within($workspace, fn () => DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, 'expense', 'out', case when n % 2000 < 500 then 'draft' else 'posted' end, ?, 100, 'EGP', 1, 100, current_date, lower('01J' || lpad((1 + n % 2000)::text, 23, '0')), now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, $account->id]));
        // Thirty days of use of each.
        DB::statement(<<<'SQL'
            insert into product_events (id, user_id, name, props, occurred_at, once_key)
            select lower(right(md5(u || '-' || d), 26)), lower('01J' || lpad(u::text, 23, '0')), case when d % 2 = 0 then 'app.used' else 'module.used' end, case when d % 2 = 0 then '{}'::jsonb else '{"module":"reports"}' end, date_trunc('day', now()) - d * interval '12 hours', u || ':' || d
            from generate_series(1, 2000) u cross join generate_series(1, 60) d
            SQL);
    };
    DB::beginTransaction();
    $import();
    DB::rollBack();
    foreach (['users', 'transactions', 'product_events'] as $table) {
        DB::statement("analyze {$table}");
    }
    $import();

    RestrictedDatabaseRole::assume();
    $times = [];
    foreach (['days=30', 'days=90', 'days=90&account_type=personal'] as $query) {
        $started = microtime(true);
        $growth = ($this->growth)($query);
        $times[$query] = (int) round((microtime(true) - $started) * 1000);
    }
    $started = microtime(true);
    panel()->getJson('/api/v1/admin/users/01j'.str_pad('1000', 23, '0', STR_PAD_LEFT).'/activity')->assertOk();
    $times['one user'] = (int) round((microtime(true) - $started) * 1000);

    expect(($this->count)('steps', 'first_transaction', 'days=90'))->toBe(1500)->and(array_filter($times, fn (int $milliseconds) => $milliseconds > 1000))->toBe([]);
});
