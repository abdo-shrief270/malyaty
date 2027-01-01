<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

/**
 * The balance of every day, counted from the tables one day after the other, without any code of the app.
 *
 * @param  array<string, int>  $rates  what 1 of a currency is worth in pounds
 * @return array<string, int>
 */
function slowly(string $workspaceId, string $userId, string $today, string $until, array $rates): array
{
    $row = fn (array $rows) => array_map(fn (object $one) => (array) $one, $rows);
    $accounts = array_column($row(DB::select("select id, currency, current_balance_amount as balance from accounts where workspace_id = ? and deleted_at is null and not is_archived and include_in_safe_to_spend and type <> 'credit_card' and (visibility = 'workspace' or owner_user_id = ?)", [$workspaceId, $userId])), null, 'id');
    $worth = fn (int $amount, string $currency): int => $currency === 'EGP' ? $amount : $amount * ($rates[$currency] ?? 0);

    $occurrences = $row(DB::select("select o.due_on, o.amount, o.currency, i.account_id, o.direction from scheduled_occurrences o join scheduled_items i on i.id = o.scheduled_item_id where o.workspace_id = ? and o.status = 'open' and o.transaction_id is null and i.status = 'active' and i.deleted_at is null", [$workspaceId]));
    $transactions = $row(DB::select("select t.occurred_on, t.amount, t.currency, t.account_id, t.direction, t.status, exists (select 1 from due_payments p where p.transaction_id = t.id) as pays from transactions t where t.workspace_id = ? and t.deleted_at is null and t.status in ('pending', 'draft')", [$workspaceId]));
    $dues = $row(DB::select("select d.due_on, d.direction, d.currency, d.amount - coalesce((select sum(p.amount) from due_payments p join transactions t on t.id = p.transaction_id where p.due_id = d.id and t.status <> 'void' and t.deleted_at is null), 0) as amount from dues d where d.workspace_id = ? and d.deleted_at is null and d.due_on is not null and d.status in ('open', 'partial')", [$workspaceId]));

    $balance = array_sum(array_map(fn (array $account) => $worth($account['balance'], $account['currency']), $accounts));
    $points = [];
    for ($day = $today; $day <= $until; $day = CarbonImmutable::parse($day)->addDay()->toDateString()) {
        $isNow = fn (string $on): bool => $on === $day || ($day === $today && $on < $today);
        foreach ($occurrences as $one) {
            if ($isNow($one['due_on']) && isset($accounts[$one['account_id']])) {
                $balance += ($one['direction'] === 'inflow' ? 1 : -1) * $worth($one['amount'], $one['currency']);
            }
        }
        foreach ($transactions as $one) {
            if ($isNow($one['occurred_on']) && isset($accounts[$one['account_id']]) && ($one['status'] === 'pending' || $one['pays'])) {
                $balance += ($one['direction'] === 'in' ? 1 : -1) * $worth($one['amount'], $one['currency']);
            }
        }
        foreach ($dues as $one) {
            if ($isNow($one['due_on'])) {
                $balance += ($one['direction'] === 'receivable' ? 1 : -1) * $worth((int) $one['amount'], $one['currency']);
            }
        }
        $points[$day] = $balance;
    }

    return $points;
}

it('has the balances that a slow count has, for each member', function (int $seed) {
    Carbon::setTestNow('2026-01-20 10:00:00');
    $random = new Randomizer(new Mt19937($seed));
    $one = fn (array $of) => $of[$random->getInt(0, count($of) - 1)];
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'forecast', 'multi_currency');
    Rates::feed('2026-01-20', ['EGP' => '50', 'AED' => '5']);
    $users = [$workspace->owner, Tenants::member($workspace)];
    $accounts = [];
    foreach ($users as $user) {
        foreach (['EGP', 'USD', 'AED', 'KWD'] as $currency) {
            $accounts[] = [Accounts::make($workspace, ['currency' => $currency, 'visibility' => $one(['workspace', 'private']), 'include_in_safe_to_spend' => $random->getInt(0, 4) > 0], $random->getInt(-100000, 900000), $user), $user];
        }
    }
    $mine = fn () => $one($accounts);
    $day = fn (int $from, int $to) => Carbon::parse('2026-02-15')->addDays($random->getInt($from, $to))->toDateString();

    for ($n = 0; $n < 25; $n++) {
        [$account, $user] = $mine();
        $kind = $one(['salary', 'recurring_income', 'recurring_expense', 'subscription', 'variable_bill']);
        repeatingItem($workspace, $account, [
            'kind' => $kind, 'title' => "Item {$n}", 'amount' => money($random->getInt(1, 90000), $account->currency), 'posting_mode' => $kind === 'variable_bill' ? 'confirm' : $one(['auto', 'confirm']),
            'schedule' => ['frequency' => $one(['weekly', 'monthly', 'yearly']), 'interval' => $random->getInt(1, 3), 'starts_on' => $day(-20, 60), 'total_occurrences' => $one([null, 3])],
        ], $user);
    }
    for ($n = 0; $n < 6; $n++) {
        [$account, $user] = $mine();
        repeatingItem($workspace, $account, [
            ...$one([
                ['kind' => 'gameya', 'amount' => money($random->getInt(1, 9000), $account->currency), 'turn' => $random->getInt(1, 5)],
                ['kind' => 'loan', 'direction' => $one(['inflow', 'outflow']), 'loan' => ['principal' => money($random->getInt(1000, 90000), $account->currency), 'annual_rate' => '12', 'method' => 'reducing']],
            ]),
            'title' => "Plan {$n}", 'posting_mode' => $one(['auto', 'confirm']), 'schedule' => ['frequency' => 'monthly', 'starts_on' => $day(-20, 30), 'total_occurrences' => 5],
        ], $user);
    }
    Carbon::setTestNow('2026-02-15 10:00:00');
    Rates::feed('2026-02-15', ['EGP' => '40', 'AED' => '4']);
    for ($n = 0; $n < 25; $n++) {
        // Nothing is recorded in a currency without a rate.
        do {
            [$account, $user] = $mine();
        } while ($account->currency === 'KWD');
        $data = ['occurred_on' => $day(-20, 90), 'status' => $one(['pending', 'draft', 'posted'])];
        $data = $data['status'] === 'posted' ? [...$data, 'occurred_on' => $day(-20, 0)] : $data;
        $one([true, false]) ? Transactions::expense($workspace, $account, $random->getInt(1, 90000), $data, $user) : Transactions::income($workspace, $account, $random->getInt(1, 90000), $data, $user);
        $due = owed($workspace, $one(['payable', 'receivable']), $random->getInt(20, 90000), $one([null, $day(-20, 90), $day(-20, 90)]), currency: $account->currency);
        owed($workspace, 'payable', 1, '2026-03-01', currency: 'KWD');
        if ($random->getInt(0, 2) === 0) {
            Tenants::within($workspace, fn () => app(RecordDuePayment::class)->handle($due, ['account_id' => $account->id, 'amount' => Money::of($random->getInt(1, 20), $account->currency), 'occurred_on' => $day(-5, 0), 'status' => $one(['pending', 'draft', 'posted'])]), as: $user);
        }
        [$other] = $one($accounts);
        if ($other->currency === $account->currency && $other->id !== $account->id && ($other->visibility === 'workspace' || $other->owner_user_id === $user->id)) {
            Transactions::transfer($workspace, $account, $other, $random->getInt(1, 5000), ['occurred_on' => $day(-20, 90), 'status' => 'pending'], $user);
        }
    }
    $this->artisan('scheduled:process --all')->assertSuccessful();

    RestrictedDatabaseRole::assume();
    $curves = [];
    foreach ($users as $user) {
        $data = Tenants::as($this, $user, $workspace)->getJson('/api/v1/forecast?months=5')->assertOk()->json('data');
        $points = Tenants::within($workspace, fn () => slowly($workspace->id, $user->id, '2026-02-15', '2026-07-15', ['USD' => 40, 'AED' => 10]));
        expect(array_column(array_map(fn (array $point) => [$point['on'], $point['balance']['amount']], $data['points']), 1, 0))->toBe($points)
            ->and($data['lowest']['balance']['amount'])->toBe(min($points))->and($data['lowest']['on'])->toBe(array_search(min($points), $points, true))->and($data['missing_currencies'])->toBe(['KWD']);
        $balance = $data['in_accounts']['amount'];
        foreach ($data['months'] as $month) {
            expect($balance += $month['money_in']['amount'] - $month['money_out']['amount'])->toBe($month['balance']['amount']);
        }

        $safe = Tenants::as($this, $user, $workspace)->getJson('/api/v1/safe-to-spend')->assertOk()->json('data');
        expect($safe['in_accounts']['amount'] - array_sum(array_column(array_column($safe['groups'], 'amount'), 'amount')))->toBe($safe['amount']['amount']);
        $curves[] = $points;
    }
    expect($curves[0])->not->toBe($curves[1]);
})->with(range(1, 12));

it('counts the days of the place the workspace is in, also when the clock changes', function (string $zone, string $now, string $today) {
    Carbon::setTestNow($now);
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => $zone]);
    Features::enable($workspace, 'forecast');
    $account = Accounts::make($workspace, [], 1000);
    $last = CarbonImmutable::parse($today)->addMonthNoOverflow()->toDateString();
    foreach ([$today, CarbonImmutable::parse($today)->addDay()->toDateString(), $last, CarbonImmutable::parse($last)->addDay()->toDateString()] as $n => $day) {
        owed($workspace, 'payable', 10 ** $n, $day);
    }
    $points = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/forecast?months=1')->assertOk()->json('data.points');
    $days = array_column($points, 'on');
    expect([$days[0], end($days)])->toBe([$today, $last])->and(count($days))->toBe(count(array_unique($days)))
        ->and(count($days))->toBe((int) CarbonImmutable::parse($today, 'UTC')->diffInDays(CarbonImmutable::parse($last, 'UTC')) + 1)
        ->and(array_column(array_column($points, 'balance'), 'amount'))->toBe([999, ...array_fill(0, count($days) - 2, 989), 889]);
})->with([
    'ten hours behind' => ['Pacific/Honolulu', '2026-12-31 05:00:00', '2026-12-30'],
    'thirteen hours ahead' => ['Pacific/Tongatapu', '2026-12-30 12:00:00', '2026-12-31'],
    'summer time begins at midnight' => ['Africa/Cairo', '2026-04-23 21:30:00', '2026-04-23'],
    'summer time begins' => ['Africa/Cairo', '2026-04-20 21:30:00', '2026-04-20'],
    'summer time ends' => ['Africa/Cairo', '2026-10-28 22:30:00', '2026-10-29'],
]);

it('answers a year with 500 items quickly', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'forecast');
    $account = Accounts::make($workspace, [], 1000);
    $item = monthly($workspace, $account, 'Rent', 100, now()->addDay()->toDateString());
    Tenants::within($workspace, function () use ($item) {
        $copy = function (string $table, string $where, string $more) use ($item): void {
            $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->where('is_generated', 'NEVER')->pluck('column_name');
            $values = $columns->map(fn (string $column) => match ($column) {
                'id' => "left(t.id, 20) || lpad(n::text, 6, '0')", $more => "left(t.{$more}, 20) || lpad(n::text, 6, '0')", default => 't."'.$column.'"'
            })->implode(', ');
            DB::insert("insert into {$table} (\"{$columns->implode('", "')}\") select {$values} from {$table} t cross join generate_series(1, 499) n where t.{$where} = ?", [$item->id]);
        };
        $copy('scheduled_items', 'id', '');
        // The last letters of their ids are different, and there are 18 of each item.
        DB::insert("insert into scheduled_occurrences (id, workspace_id, scheduled_item_id, due_on, direction, amount, currency, status, created_at, updated_at)
            select lower('01J' || lpad((row_number() over ())::text, 23, '0')), o.workspace_id, i.id, o.due_on, o.direction, o.amount, o.currency, o.status, now(), now() from scheduled_occurrences o join scheduled_items i on i.id <> o.scheduled_item_id where o.scheduled_item_id = ?", [$item->id]);
    });
    DB::statement('analyze scheduled_items');
    DB::statement('analyze scheduled_occurrences');
    RestrictedDatabaseRole::assume();
    $times = [];
    for ($i = 0; $i < 5; $i++) {
        $started = microtime(true);
        $data = Tenants::as($this, $workspace->owner, $workspace)->getJson('/api/v1/forecast?months=12')->assertOk()->json('data');
        $times[] = (int) round((microtime(true) - $started) * 1000);
    }
    expect(end($data['points'])['balance']['amount'])->toBe(1000 - 500 * 12 * 100);
    sort($times);
    // Less than 300 ms on a small machine that has nothing else to do. The bound leaves room for a busy one.
    expect($times[2])->toBeLessThan(1500);
});
