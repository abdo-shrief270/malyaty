<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

/**
 * What the contract promises of the cash flow, over random entries in three currencies whose rates change every few days
 * and never come out even. The seed is in the name of the test.
 */
it('adds up, goes on where it stopped and ends with GET /accounts', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    $day = fn (int $n): string => Carbon::parse('2028-01-01')->addDays($n)->toDateString();
    // The 10th of March: 69 days after the first of January.
    Carbon::setTestNow('2028-03-10 10:00:00');
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    for ($n = -20; $n <= 69; $n += $random->getInt(1, 9)) {
        Rates::feed($day($n), ['EGP' => $random->getInt(40, 60).'.'.$random->getInt(100, 999), 'EUR' => '0.'.$random->getInt(7000, 9999)]);
    }
    foreach ([$day(30), $day(59), $day(69)] as $on) {
        Rates::override($workspace, $on, $pick(['USD', 'EUR']), 'EGP', $random->getInt(40, 60).'.'.$random->getInt(1, 99));
    }
    $member = Tenants::member($workspace);
    $users = [$workspace->owner, $member];
    $accounts = [];
    foreach (['EGP', 'USD', 'EUR', 'USD', 'EUR'] as $currency) {
        $accounts[] = [null, Accounts::make($workspace, ['currency' => $currency, 'opening_on' => $day($random->getInt(-15, 60))], $random->getInt(-9999, 99999))];
        foreach ($users as $user) {
            $accounts[] = [$user, Accounts::make($workspace, ['currency' => $currency, 'visibility' => 'private', 'opening_on' => $day($random->getInt(-15, 60))], $random->getInt(-9999, 99999), $user)];
        }
    }
    $seenBy = fn ($user) => array_values(array_map(fn (array $row) => $row[1], array_filter($accounts, fn (array $row) => $row[0] === null || $row[0]->is($user))));
    $transfer = fn ($from, $to, int $amount, string $on, $user) => Transactions::transfer($workspace, $from, $to, $amount, [
        'occurred_on' => $on, ...($from->currency === $to->currency ? [] : ['received' => Money::of($random->getInt(1, 90000), $to->currency)]),
    ], $user);
    $handed = ['expense' => handedOver($workspace), 'income' => handedOver($workspace, 'test_borrowed')];
    for ($i = 0; $i < 60; $i++) {
        $user = $pick($users);
        [$account, $other] = [$pick($seenBy($user)), $pick($seenBy($user))];
        $on = $day($random->getInt(-15, 69));
        $type = $pick(['income', 'expense', 'transfer', 'transfer']);
        if ($type !== 'transfer') {
            // Counted, handed over, or some of each.
            $amount = $random->getInt(2, 9999);
            $own = $random->getInt(0, 2) > 0 ? $random->getInt(1, $amount - 1) : 0;
            $lines = $random->getInt(0, 1) === 0 ? [] : ['lines' => $own === 0 ? [['category_id' => $handed[$type]->id]] : [['amount' => Money::of($own, $account->currency)], ['category_id' => $handed[$type]->id, 'amount' => Money::of($amount - $own, $account->currency)]]];
            Transactions::{$type}($workspace, $account, $amount, ['occurred_on' => $on, ...$lines, ...($account->currency === 'EGP' || $random->getInt(0, 2) > 0 ? [] : ['fx_typed' => ['rate' => '33.33', 'per' => $account->currency]])], $user);
        } elseif (! $account->is($other)) {
            $transfer($account, $other, $random->getInt(1, 9999), $on, $user);
        }
    }
    // Some are emptied, and archived on a day after which the rates went on.
    foreach ([2, 3, 7, 9] as $n) {
        [$user, $account] = $accounts[$n];
        $user ??= $workspace->owner;
        $balance = balanceOf($account);
        if ($balance !== 0) {
            $balance > 0 ? $transfer($account, $accounts[0][1], $balance, $day(62), $user) : Transactions::income($workspace, $account, -$balance, ['occurred_on' => $day(62)], $user);
        }
        Tenants::as($this, $user, $workspace)->postJson("/api/v1/accounts/{$account->id}/archive")->assertOk();
        expect(balanceOf($account))->toBe(0);
    }

    foreach ($users as $user) {
        $net = Tenants::as($this, $user, $workspace)->getJson('/api/v1/accounts')->assertOk()->json('meta.totals');
        expect($net['missing_currencies'])->toBe([]);
        $filters = [[], ...array_map(fn ($account) => ['account_id' => $account->id], [$accounts[3][1], $pick($seenBy($user)), $pick($seenBy($user))])];
        foreach ([[-31, 69], [0, 90], [$random->getInt(-10, 60), 69], [69, 69], [75, 80], [$random->getInt(-10, 20), $random->getInt(21, 68)]] as [$from, $to]) {
            foreach ($filters as $filter) {
                foreach (['month', 'week'] as $interval) {
                    $report = reportFor($this, $workspace, $user, 'cash-flow', ['from' => $day($from), 'to' => $day($to), 'interval' => $interval, 'filter' => $filter]);
                    $buckets = array_map(amountsOf(...), $report['buckets']);
                    $totals = amountsOf($report['totals']);
                    foreach ([$totals, ...$buckets] as $flow) {
                        expect($flow['start_balance'] + $flow['opening_balances'] + $flow['income'] - $flow['expense'] + $flow['loans_in'] - $flow['loans_out'] + $flow['moved_in'] - $flow['moved_out'] + $flow['rate_difference'])->toBe($flow['end_balance']);
                    }
                    foreach (array_keys(array_slice($buckets, 1)) as $n) {
                        expect($buckets[$n + 1]['start_balance'])->toBe($buckets[$n]['end_balance']);
                    }
                    foreach (['opening_balances', 'income', 'expense', 'loans_in', 'loans_out', 'moved_in', 'moved_out', 'rate_difference'] as $kind) {
                        expect(array_sum(array_column($buckets, $kind)))->toBe($totals[$kind]);
                    }
                    expect($report['missing_currencies'])->toBe([])->and($buckets[0]['start_balance'])->toBe($totals['start_balance'])->and(end($buckets)['end_balance'])->toBe($totals['end_balance']);

                    if ($to < 69) {
                        continue;
                    }
                    if ($filter === []) {
                        expect($totals['end_balance'])->toBe($net['net']['amount']);
                    } else {
                        $account = array_find($accounts, fn (array $row) => $row[1]->id === $filter['account_id'])[1];
                        $worth = Tenants::within($workspace, fn () => app(ExchangeRates::class)->convert($account->refresh()->current_balance, 'EGP')->amount);
                        expect($totals['end_balance'])->toBe($worth);
                    }
                }
            }
        }
    }
    Transactions::assertBalanced($workspace);
})->with(range(1, 5));
