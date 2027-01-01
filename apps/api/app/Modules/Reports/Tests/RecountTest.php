<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Actions\UpdateCategory;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

/**
 * Random entries of two members (splits, currencies, transfers of every sort, void, pending and drafts, private accounts of
 * both), and every report counted again row by row for each of them. The seed is in the name of the test.
 */
it('says what the rows say, to each member', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    Carbon::setTestNow('2028-03-15 10:00:00');
    // Rates that change in between and give whole piastres: 52 and later 60 pounds for a dollar, 1.25 dollars for a euro.
    Rates::feed('2027-12-01', ['EGP' => '52', 'EUR' => '0.8']);
    Rates::feed('2028-02-10', ['EGP' => '60', 'EUR' => '0.8']);
    $rate = fn (string $currency, string $day, int $amount): int => $amount * match (true) {
        $currency === 'EGP' => 1,
        $currency === 'USD' => $day < '2028-02-10' ? 52 : 60,
        $currency === 'EUR' => $day < '2028-02-10' ? 65 : 75,
    };
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $users = [$workspace->owner, Tenants::member($workspace)];
    $accounts = [];
    foreach ($users as $user) {
        foreach (['EGP', 'EGP', 'USD', 'EUR'] as $currency) {
            foreach (['workspace', 'private'] as $visibility) {
                $accounts[] = [$user, Accounts::make($workspace, ['currency' => $currency, 'visibility' => $visibility, 'opening_on' => $pick(['2027-12-10', '2028-01-31', '2028-02-29', '2028-03-15'])], $random->getInt(-5000, 90000), $user)];
            }
        }
    }
    $food = categoryOf($workspace);
    $expenses = [null, $food, categoryOf($workspace, 'Restaurants', parent: $food), categoryOf($workspace, 'Market', parent: $food), $old = categoryOf($workspace, 'Old'), categoryOf($workspace, 'Rent'), handedOver($workspace)];
    $incomes = [null, categoryOf($workspace, 'Salary', 'income'), categoryOf($workspace, 'Sales', 'income'), handedOver($workspace, 'test_borrowed')];
    [$tag, $contact] = [tagOf($workspace, 'trip'), contactOf($workspace)];
    $days = ['2027-12-15', '2027-12-31', '2028-01-01', '2028-01-31', '2028-02-01', '2028-02-09', '2028-02-10', '2028-02-28', '2028-02-29', '2028-03-01', '2028-03-03', '2028-03-04', '2028-03-15'];

    for ($i = 0; $i < 90; $i++) {
        $user = $pick($users);
        $mine = array_values(array_filter($accounts, fn (array $row) => $row[1]->visibility === 'workspace' || $row[0]->is($user)));
        [$account, $other] = [$pick($mine)[1], $pick($mine)[1]];
        $amount = $random->getInt(10, 9999);
        $data = ['occurred_on' => $pick($days), 'status' => $pick(['posted', 'posted', 'posted', 'posted', 'draft', 'pending']), 'tag_ids' => $pick([[], [$tag->id]]), 'contact_id' => $pick([null, $contact->id])];
        $type = $pick(['expense', 'expense', 'income', 'transfer']);
        if ($type === 'transfer') {
            if ($account->is($other)) {
                continue;
            }
            // Never quite the rate of the day: what the other side says is not what the feed says.
            $received = max(1, intdiv($rate($account->currency, $data['occurred_on'], $amount) * $random->getInt(90, 110), 100 * intdiv($rate($other->currency, $data['occurred_on'], 100), 100)));
            [$row] = Transactions::transfer($workspace, $account, $other, $amount, [...$data, ...($account->currency === $other->currency ? [] : ['received' => Money::of($received, $other->currency)])], $user);
        } else {
            $categories = $type === 'income' ? $incomes : $expenses;
            $split = $random->getInt(1, $amount - 1);
            $lines = $pick([[['category_id' => $pick($categories)?->id]], [
                ['category_id' => $pick($categories)?->id, 'amount' => Money::of($split, $account->currency)],
                ['category_id' => $pick($categories)?->id, 'amount' => Money::of($amount - $split, $account->currency)],
            ]]);
            $row = Transactions::{$type}($workspace, $account, $amount, [...$data, 'lines' => $lines], $user);
        }
        if ($data['status'] !== 'draft' && $random->getInt(0, 9) === 0) {
            Tenants::within($workspace, fn () => app(VoidTransaction::class)->handle($row, 'x'), as: $user);
        }
    }
    Tenants::within($workspace, fn () => app(UpdateCategory::class)->handle($old, ['is_archived' => true]), as: $workspace->owner);

    $seen = [];
    foreach ($users as $user) {
        $recount = new Recount($workspace, $user, $rate);
        $visible = array_values(array_filter($accounts, fn (array $row) => $row[1]->visibility === 'workspace' || $row[0]->is($user)));
        foreach ([
            ['2028-02-01', '2028-02-29', '2028-01-01', '2028-01-31'],
            ['2028-01-15', '2028-03-15', '2027-11-15', '2028-01-14'],
            ['2028-03-01', '2028-03-31', '2028-02-01', '2028-02-15'],
            ['2027-12-01', '2028-03-15', '2027-08-17', '2027-11-30'],
            ['2028-02-10', '2028-02-10', '2028-02-09', '2028-02-09'],
        ] as [$from, $to, $before, $until]) {
            foreach ([[], ['account_id' => $pick($visible)[1]->id], ['tag_id' => $tag->id], ['contact_id' => $contact->id], ['category_id' => $food->id], ['category_id' => $expenses[2]->id, 'tag_id' => $tag->id], ['category_id' => $expenses[6]->id]] as $filters) {
                $period = ['from' => $from, 'to' => $to];
                foreach (isset($filters['category_id']) ? ['expense'] : ['expense', 'income'] as $type) {
                    $report = reportFor($this, $workspace, $user, 'by-category', [...$period, 'filter' => $filters, 'type' => $type]);
                    [$total, $parents, $all] = $recount->byCategory($from, $to, [...$filters, 'type' => $type]);
                    expect($report['total'])->toBe(money($total))
                        ->and($report['previous'])->toBe(['from' => $before, 'to' => $until, 'total' => money($recount->byCategory($before, $until, [...$filters, 'type' => $type])[0])])
                        ->and(array_sum(array_map(fn (array $entry) => $entry['amount']['amount'], $report['categories'])))->toBe($total);
                    $amounts = [];
                    foreach ($report['categories'] as $entry) {
                        $id = $entry['category']['id'] ?? '';
                        $amounts[$id] = $entry['amount']['amount'];
                        expect($entry['own_amount']['amount'])->toBe($all[$id] ?? 0)->and($entry['share'])->toBe($total === 0 ? 0 : (int) round($entry['amount']['amount'] * 10000 / $total));
                        foreach ($entry['children'] as $child) {
                            expect($child['amount']['amount'])->toBe($all[$child['category']['id']]);
                        }
                    }
                    expect($amounts)->toEqual($parents);
                }

                foreach ($filters === [] ? ['month', 'week'] : [$pick(['month', 'week'])] as $interval) {
                    $trend = reportFor($this, $workspace, $user, 'trend', [...$period, 'filter' => $filters, 'interval' => $interval]);
                    expect(amountsOf($trend['totals']))->toBe($recount->trend($from, $to, $filters));
                    foreach ($trend['buckets'] as $bucket) {
                        expect(amountsOf($bucket))->toBe($recount->trend($bucket['from'], $bucket['to'], $filters));
                    }
                    if (array_diff_key($filters, ['account_id' => 1]) !== []) {
                        continue;
                    }
                    $flow = reportFor($this, $workspace, $user, 'cash-flow', [...$period, 'filter' => $filters, 'interval' => $interval]);
                    expect(amountsOf($flow['totals']))->toBe($recount->cashFlow($from, $to, $filters['account_id'] ?? null))
                        ->and($flow['missing_currencies'])->toBe([])
                        ->and(amountsOf($flow['totals']))->toMatchArray(['income' => $trend['totals']['income']['amount'], 'expense' => $trend['totals']['expense']['amount']]);
                    foreach ($flow['buckets'] as $bucket) {
                        expect(amountsOf($bucket))->toBe($recount->cashFlow($bucket['from'], $bucket['to'], $filters['account_id'] ?? null));
                    }
                }
            }
        }

        // The accounts in the base currency end today with their balances.
        foreach ($visible as [, $account]) {
            if ($account->currency === 'EGP') {
                expect(reportFor($this, $workspace, $user, 'cash-flow', ['from' => '2028-03-01', 'to' => '2028-03-15', 'filter' => ['account_id' => $account->id]])['totals']['end_balance']['amount'])->toBe(balanceOf($account));
            }
        }
        $seen[] = reportFor($this, $workspace, $user, 'cash-flow', ['from' => '2027-12-01', 'to' => '2028-03-15'])['totals'];
    }
    // They do not see the same.
    expect($seen[0])->not->toBe($seen[1]);
})->with(range(1, 4));
