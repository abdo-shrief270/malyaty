<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

/** As in ManyRowsTest of Reports: the role of production, and first right after an import, when PostgreSQL still takes the tables for empty. */
it('answers quickly over 50,000 transactions, also right after an import', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'cost_centers');
    $member = Tenants::member($workspace);
    $accounts = [Accounts::make($workspace), Accounts::make($workspace, ['visibility' => 'private'], as: $member)];
    $car = carOf($workspace);
    $other = carOf($workspace, ['name' => 'Van']);
    foreach (range(1, 20) as $number) {
        reminderOf($workspace, $number % 2 === 0 ? $car : $other, ['due_on' => null, 'due_odometer' => $number * 1000]);
    }
    $categories = array_map(fn (int $n) => categoryOf($workspace, "C{$n}"), range(1, 20));

    // Every second line is for the car, and each tenth of them has a fuel log: 2,500 of them, a full tank every 40 km.
    $import = fn () => Tenants::within($workspace, function () use ($workspace, $member, $accounts, $categories, $car, $other) {
        DB::statement(<<<'SQL'
            insert into transactions (id, workspace_id, type, direction, status, account_id, amount, currency, fx_rate, base_amount, occurred_on, visibility, owner_user_id, created_by, created_at, updated_at)
            select lower('01J' || lpad(n::text, 23, '0')), ?, 'expense', 'out', case when n % 50 = 2 then 'pending' else 'posted' end, case when n % 4 = 2 then ? else ? end, 100 + n % 9000, 'EGP', 1, 100 + n % 9000,
                ?::date - n / 28, case n % 4 when 2 then 'private' else 'workspace' end, case n % 4 when 2 then ? end, ?, now(), now()
            from generate_series(1, 50000) n
            SQL, [$workspace->id, $accounts[1]->id, $accounts[0]->id, now('Africa/Cairo')->toDateString(), $member->id, $workspace->owner_id]);
        DB::statement(<<<'SQL'
            insert into transaction_lines (id, workspace_id, transaction_id, position, category_id, cost_center_id, amount, base_amount, created_at, updated_at)
            select t.id, t.workspace_id, t.id, 0, (?::text[])[1 + right(t.id, 5)::int % 20], case when right(t.id, 5)::int % 2 = 0 then ? else ? end, t.amount, t.base_amount, now(), now()
            from transactions t where t.workspace_id = ?
            SQL, ['{'.implode(',', array_map(fn ($category) => $category->id, $categories)).'}', $car->id, $other->id, $workspace->id]);
        DB::statement(<<<'SQL'
            insert into asset_logs (id, workspace_id, cost_center_id, logged_on, odometer, fuel_liters, is_full_tank, transaction_id, created_by, created_at, updated_at)
            select t.id, t.workspace_id, ?, t.occurred_on, 100000 - 2 * right(t.id, 5)::int, 3, true, t.id, t.created_by, now(), now()
            from transactions t where t.workspace_id = ? and right(t.id, 5)::int % 20 = 0
            SQL, [$car->id, $workspace->id]);
    });
    // Counted while they have pages and no rows, the worst statistics there are.
    DB::beginTransaction();
    $import();
    DB::rollBack();
    $tables = ['transactions', 'transaction_lines', 'asset_logs'];
    foreach ($tables as $table) {
        DB::statement("analyze {$table}");
    }
    $import();

    $times = [];
    $get = function (string $when, string $url) use (&$times, $member, $workspace) {
        $started = microtime(true);
        $answer = Tenants::as($this, $member, $workspace)->getJson("/api/v1/{$url}")->assertOk()->json();
        $times["{$when}: {$url}"] = (int) round((microtime(true) - $started) * 1000);

        return $answer;
    };
    $from = now()->subYears(5)->toDateString();
    $to = now('Africa/Cairo')->toDateString();
    $all = fn (string $when) => array_map(fn (string $url) => $get($when, $url), [
        "cost-centers/{$car->id}/summary", "cost-centers/{$car->id}/summary?from={$from}&to={$to}", "cost-centers/{$car->id}/logs?limit=100", 'cost-centers', 'dashboard?keys=asset_reminders',
    ]);
    RestrictedDatabaseRole::assume();
    $get('first', 'me/capabilities');
    $before = $all('after an import');
    DB::statement('reset role');
    foreach ($tables as $table) {
        DB::statement("analyze {$table}");
    }
    RestrictedDatabaseRole::assume();
    expect($all('with statistics'))->toBe($before);
    // Only now, as in ManyRowsTest of Transactions: with the worst statistics this list is slow with every filter over lines.
    $get('with statistics', "transactions?filter[cost_center_id]={$car->id}");
    $five = $before[1]['data'];
    // 3 litres every 40 km.
    expect($five['fuel'])->toMatchArray(['distance' => 2499 * 40, 'per_100_km' => '7.5'])->and($five['fuel']['cost_per_km']['amount'])->toBeGreaterThan(0)->and($five['categories'])->toHaveCount(10);
    // Each takes less than half a second on a small machine. The bound leaves room for a busy one; a wrong plan takes ten seconds.
    expect(array_filter($times, fn (int $milliseconds) => $milliseconds > 3000))->toBe([]);
});
