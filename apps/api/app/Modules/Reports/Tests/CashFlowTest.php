<?php

use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->account = fn (int $opening = 0, string $on = '2026-01-01', array $data = [], $as = null) => Accounts::make($this->workspace, ['opening_on' => $on, ...$data], $opening, $as);
    $this->report = fn (array $query = [], $user = null) => reportFor($this, $this->workspace, $user ?? $this->owner, 'cash-flow', $query);
    $this->totals = fn (array $query = [], $user = null) => flowOf(($this->report)($query, $user)['totals']);
    $this->today = ['from' => '2026-03-01', 'to' => '2026-03-15'];
    // start, opened, income, expense, moved in, moved out, rate difference, end
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

/**
 * The numbers of a cash flow in their order, without the loans, of which these tests have none.
 *
 * @return list<int>
 */
function flowOf(array $numbers): array
{
    $amounts = amountsOf($numbers);
    expect([$amounts['loans_in'], $amounts['loans_out']])->toBe([0, 0]);

    return array_values(array_diff_key($amounts, ['loans_in' => 0, 'loans_out' => 0]));
}

it('goes from bucket to bucket without a gap', function () {
    [$cash, $bank] = [($this->account)(1000), ($this->account)(500, '2026-02-10')];
    ($this->account)(-300, '2026-03-15', ['type' => 'credit_card']);
    Transactions::income($this->workspace, $cash, 40, ['occurred_on' => '2026-01-31']);
    Transactions::expense($this->workspace, $bank, 7, ['occurred_on' => '2026-02-28']);
    Transactions::transfer($this->workspace, $cash, $bank, 250, ['occurred_on' => '2026-02-20']);

    $report = ($this->report)(['from' => '2026-02-01', 'to' => '2026-03-15']);
    expect(array_map(fn (array $bucket) => [$bucket['from'], $bucket['to'], $bucket['is_partial'], ...flowOf($bucket)], $report['buckets']))->toBe([
        ['2026-02-01', '2026-02-28', false, 1040, 500, 0, 7, 0, 0, 0, 1533],
        ['2026-03-01', '2026-03-15', true, 1533, -300, 0, 0, 0, 0, 0, 1233],
    ])->and(flowOf($report['totals']))->toBe([1040, 200, 0, 7, 0, 0, 0, 1233])
        ->and($report)->toMatchArray(['is_converted' => false, 'missing_currencies' => []]);
});

it('ends today with the balances of the accounts, archived ones too', function () {
    [$cash, $bank] = [($this->account)(1000), ($this->account)(500, '2026-02-10')];
    Transactions::expense($this->workspace, $bank, 90, ['occurred_on' => '2025-06-01']);
    Transactions::transfer($this->workspace, $bank, $cash, 33);
    Tenants::as($this, $this->owner, $this->workspace)->postJson("/api/v1/accounts/{$bank->id}/archive")->assertOk();
    $balances = Tenants::as($this, $this->owner, $this->workspace)->getJson('/api/v1/accounts')->assertOk()->json('meta.totals.net.amount');
    foreach ([$this->today, [], ['from' => '2026-03-15', 'to' => '2026-03-15'], ['from' => '2022-01-01', 'to' => '2026-12-31', 'interval' => 'week']] as $period) {
        expect(($this->totals)($period)[7])->toBe($balances)->toBe(1410);
    }
    // Before anything was there.
    expect(($this->totals)(['from' => '2025-01-01', 'to' => '2025-05-31']))->toBe([0, 0, 0, 0, 0, 0, 0, 0]);
});

it('shows moves to accounts outside it as numbers of their own', function () {
    [$cash, $bank] = [($this->account)(1000), ($this->account)()];
    Transactions::transfer($this->workspace, $cash, $bank, 250);
    Transactions::transfer($this->workspace, $bank, $cash, 50, ['occurred_on' => '2026-02-01']);
    expect(($this->totals)($this->today))->toBe([1000, 0, 0, 0, 0, 0, 0, 1000])
        ->and(($this->totals)([...$this->today, 'filter' => ['account_id' => $cash->id]]))->toBe([1050, 0, 0, 0, 0, 250, 0, 800])
        ->and(($this->totals)([...$this->today, 'filter' => ['account_id' => $bank->id]]))->toBe([-50, 0, 0, 0, 250, 0, 0, 200]);
});

it('shows a move to a private account of somebody else, and nothing of that account', function () {
    $member = Tenants::member($this->workspace);
    [$shared, $secret] = [($this->account)(1000), ($this->account)(5000, '2026-03-02', ['visibility' => 'private'], $member)];
    Transactions::transfer($this->workspace, $shared, $secret, 250, as: $member);
    Transactions::expense($this->workspace, $secret, 7, as: $member);
    expect(($this->totals)($this->today))->toBe([1000, 0, 0, 0, 0, 250, 0, 750])
        ->and(($this->totals)($this->today, $member))->toBe([1000, 5000, 0, 7, 0, 0, 0, 5993]);

    // It is shared now: the same for everybody.
    Tenants::as($this, $member, $this->workspace)->patchJson("/api/v1/accounts/{$secret->id}", ['visibility' => 'workspace'])->assertOk();
    expect(($this->totals)($this->today))->toBe([1000, 5000, 0, 7, 0, 0, 0, 5993]);
});

it('counts entries in other currencies with the worth of their day, and balances with the rate of theirs', function () {
    Rates::feed('2026-01-01', ['EGP' => '40']);
    Rates::feed('2026-03-01', ['EGP' => '50']);
    [$dollars, $pounds] = [($this->account)(1000, data: ['currency' => 'USD']), ($this->account)(100000)];
    Transactions::expense($this->workspace, $dollars, 100);
    // Bought at a rate of their own: both sides are worth the pounds.
    Transactions::transfer($this->workspace, $pounds, $dollars, 5500, ['received' => Money::of(100, 'USD')]);
    $report = ($this->report)($this->today);
    expect(flowOf($report['totals']))->toBe([140000, 0, 0, 5000, 0, 0, 9500, 144500])->and($report['is_converted'])->toBeTrue()
        ->and(($this->totals)([...$this->today, 'filter' => ['account_id' => $dollars->id]]))->toBe([40000, 0, 0, 5000, 5500, 0, 9500, 50000])
        ->and(($this->report)([...$this->today, 'filter' => ['account_id' => $pounds->id]])['is_converted'])->toBeFalse();
    expect(Tenants::as($this, $this->owner, $this->workspace)->getJson('/api/v1/accounts')->json('meta.totals.net.amount'))->toBe(144500);
});

it('does not tell the worth that only a hidden side knows', function (bool $isIncoming) {
    Rates::feed('2026-03-01', ['EGP' => '50']);
    $member = Tenants::member($this->workspace);
    [$dollars, $secret] = [($this->account)(0, data: ['currency' => 'USD']), ($this->account)(0, data: ['visibility' => 'private'], as: $member)];
    // 1,000 dollars for 43,210 pounds, and the pounds are nobody's business. The dollars at the rate of the day are 50,000.
    $isIncoming
        ? Transactions::transfer($this->workspace, $secret, $dollars, 4321000, ['received' => Money::of(100000, 'USD')], $member)
        : Transactions::transfer($this->workspace, $dollars, $secret, 100000, ['received' => Money::of(4321000, 'EGP')], $member);
    $seen = $isIncoming ? [0, 0, 0, 0, 5000000, 0, 0, 5000000] : [0, 0, 0, 0, 0, 5000000, 0, -5000000];
    $known = $isIncoming ? [0, 0, 0, 0, 4321000, 0, 679000, 5000000] : [0, 0, 0, 0, 0, 4321000, -679000, -5000000];
    foreach ([[], ['filter' => ['account_id' => $dollars->id]]] as $filter) {
        expect(($this->totals)([...$this->today, ...$filter]))->toBe($seen);
        // Before the period it is in what the accounts had.
        expect(($this->totals)(['from' => '2026-03-16', 'to' => '2026-03-20', ...$filter])[0])->toBe($seen[7]);
    }
    expect(($this->totals)([...$this->today, 'filter' => ['account_id' => $dollars->id]], $member))->toBe($known)
        ->and(json_encode(($this->report)($this->today)))->not->toContain('4321000');
})->with(['into the shared account' => [true], 'out of it' => [false]]);

it('leaves nothing of an account in another currency that was emptied and archived', function () {
    Rates::feed('2026-01-01', ['EGP' => '40']);
    Rates::feed('2026-02-01', ['EGP' => '50']);
    [$dollars, $pounds] = [($this->account)(1000, '2026-01-10', ['currency' => 'USD']), ($this->account)(0, '2026-01-10')];
    // Each dollar came in at 40 and left at 50.
    Transactions::transfer($this->workspace, $dollars, $pounds, 1000, ['received' => Money::of(50000, 'EGP'), 'occurred_on' => '2026-02-20']);
    Tenants::as($this, $this->owner, $this->workspace)->postJson("/api/v1/accounts/{$dollars->id}/archive")->assertOk();

    $report = ($this->report)(['from' => '2026-01-01', 'to' => '2026-03-31']);
    expect(array_map(fn (array $bucket) => flowOf($bucket), $report['buckets']))->toBe([
        [0, 40000, 0, 0, 0, 0, 0, 40000], [40000, 0, 0, 0, 0, 0, 10000, 50000], [50000, 0, 0, 0, 0, 0, 0, 50000],
    ])->and(flowOf($report['totals']))->toBe([0, 40000, 0, 0, 0, 0, 10000, 50000])
        ->and(($this->totals)(['from' => '2026-01-01', 'to' => '2026-03-31', 'filter' => ['account_id' => $dollars->id]]))->toBe([0, 40000, 0, 0, 0, 50000, 10000, 0])
        ->and(Tenants::as($this, $this->owner, $this->workspace)->getJson('/api/v1/accounts')->json('meta.totals.net.amount'))->toBe(50000);
});

it('values a balance at the end of its day, with the rate of the workspace too', function () {
    Rates::feed('2026-01-01', ['EGP' => '40']);
    ($this->account)(1000, '2026-01-10', ['currency' => 'USD']);
    // Only for this one day, which is the last of a bucket.
    Rates::override($this->workspace, '2026-01-31', 'USD', 'EGP', '45');
    $ends = fn (array $period) => array_map(fn (array $bucket) => flowOf($bucket), ($this->report)($period)['buckets']);
    expect($ends(['from' => '2026-01-01', 'to' => '2026-02-28']))->toBe([[0, 40000, 0, 0, 0, 0, 5000, 45000], [45000, 0, 0, 0, 0, 0, -5000, 40000]])
        ->and($ends(['from' => '2026-02-01', 'to' => '2026-02-01']))->toBe([[45000, 0, 0, 0, 0, 0, -5000, 40000]]);
});

it('answers the same whatever a hidden side was worth', function (bool $isIncoming, string $hidden) {
    // The rates change before, on and after the days of the transfers.
    foreach (['2026-01-01' => '40', '2026-02-10' => '47.3', '2026-02-20' => '52.11', '2026-03-10' => '49'] as $day => $rate) {
        Rates::feed($day, ['EGP' => $rate, 'EUR' => '0.8']);
    }
    $answers = [];
    foreach ([1000, 777777] as $worth) {
        $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
        $member = Tenants::member($workspace);
        $dollars = Accounts::make($workspace, ['currency' => 'USD', 'opening_on' => '2026-01-05'], 50000);
        $secret = Accounts::make($workspace, ['currency' => $hidden, 'visibility' => 'private', 'opening_on' => '2026-01-05'], 0, $member);
        foreach (['2026-01-20', '2026-02-10', '2026-03-02'] as $day) {
            $isIncoming
                ? Transactions::transfer($workspace, $secret, $dollars, $worth, ['received' => Money::of(1234, 'USD'), 'occurred_on' => $day], $member)
                : Transactions::transfer($workspace, $dollars, $secret, 1234, ['received' => Money::of($worth, $hidden), 'occurred_on' => $day], $member);
        }
        foreach ([[], ['filter' => ['account_id' => $dollars->id]]] as $filter) {
            $answers[$worth][] = reportFor($this, $workspace, $workspace->owner, 'cash-flow', ['from' => '2026-01-01', 'to' => '2026-03-15', 'interval' => 'week', ...$filter]);
        }
        $answers["{$worth} seen"] = reportFor($this, $workspace, $member, 'cash-flow', ['from' => '2026-01-01', 'to' => '2026-03-15', 'filter' => ['account_id' => $dollars->id]]);
    }
    expect($answers[1000])->toBe($answers[777777])->and($answers[1000][0]['totals']['rate_difference']['amount'])->not->toBe(0);
    // The one it belongs to does see it, unless what went out has a rate of its own.
    expect($answers['1000 seen'] === $answers['777777 seen'])->toBe(! $isIncoming && $hidden === 'EUR');
})->with(['into the shared account' => [true], 'out of it' => [false]])->with(['EGP', 'EUR']);

it('still adds up when a currency gets its first rate late', function () {
    $dollars = ($this->account)(1000, '2026-01-10', ['currency' => 'USD']);
    ($this->account)(500, '2026-01-10');
    Transactions::income($this->workspace, $dollars, 100, ['occurred_on' => '2026-01-20', 'fx_typed' => ['rate' => '30', 'per' => 'USD']]);
    Rates::feed('2026-02-10', ['EGP' => '40']);
    $report = ($this->report)(['from' => '2026-01-01', 'to' => '2026-03-31']);
    // Left out until there is a rate: the opening balance, and what is there at the end of January. The income is known.
    expect($report['missing_currencies'])->toBe(['USD'])
        ->and(array_map(fn (array $bucket) => flowOf($bucket), $report['buckets']))->toBe([
            [0, 500, 3000, 0, 0, 0, -3000, 500], [500, 0, 0, 0, 0, 0, 44000, 44500], [44500, 0, 0, 0, 0, 0, 0, 44500],
        ])->and(flowOf($report['totals']))->toBe([0, 500, 3000, 0, 0, 0, 41000, 44500]);
    expect(($this->report)(['from' => '2026-03-01', 'to' => '2026-03-31']))->toMatchArray(['missing_currencies' => []]);
});

it('names a currency without a rate, and only one the caller sees', function () {
    $member = Tenants::member($this->workspace);
    ($this->account)(700, data: ['currency' => 'USD']);
    ($this->account)(0, data: ['currency' => 'EUR']);
    ($this->account)(900, data: ['currency' => 'JPY', 'visibility' => 'private'], as: $member);
    ($this->account)(1000);
    expect(($this->report)($this->today))->toMatchArray(['missing_currencies' => ['USD'], 'is_converted' => true])
        ->and(($this->totals)($this->today)[7])->toBe(1000)
        ->and(($this->report)($this->today, $member)['missing_currencies'])->toBe(['JPY', 'USD'])
        // Nothing of it is in there yet.
        ->and(($this->report)(['from' => '2025-01-01', 'to' => '2025-01-31'])['missing_currencies'])->toBe([]);

    // Too large to convert is as good as no rate.
    Rates::feed('2026-01-01', ['EGP' => '50', 'JPY' => '150', 'EUR' => '0.8']);
    ($this->account)(AccountRules::MAX_AMOUNT, data: ['currency' => 'EUR']);
    ($this->account)(AccountRules::MAX_AMOUNT, data: ['currency' => 'EUR']);
    expect(($this->report)($this->today)['missing_currencies'])->toBe(['EUR'])->and(($this->totals)($this->today)[7])->toBe(36000);
});

it('keeps money that only changed hands apart, line by line', function () {
    [$lent, $borrowed] = [handedOver($this->workspace), handedOver($this->workspace, 'test_borrowed')];
    $account = ($this->account)(100000);
    $food = categoryOf($this->workspace);
    Transactions::expense($this->workspace, $account, 30000, ['occurred_on' => '2026-03-02', 'lines' => [['category_id' => $lent->id]]]);
    Transactions::income($this->workspace, $account, 8000, ['occurred_on' => '2026-03-03', 'lines' => [['category_id' => $borrowed->id]]]);
    // A dinner for three: a third of it is what it cost.
    Transactions::expense($this->workspace, $account, 900, ['occurred_on' => '2026-03-04', 'lines' => [
        ['category_id' => $food->id, 'amount' => Money::of(300, 'EGP')], ['category_id' => $lent->id, 'amount' => Money::of(600, 'EGP')],
    ]]);
    $march = ['from' => '2026-03-01', 'to' => '2026-03-31'];

    expect(array_filter(amountsOf(($this->report)($march)['totals'])))
        ->toBe(['start_balance' => 100000, 'expense' => 300, 'loans_in' => 8000, 'loans_out' => 30600, 'end_balance' => 77100]);
    $of = fn (string $report, array $query = []) => reportFor($this, $this->workspace, $this->owner, $report, [...$march, ...$query]);
    expect(namedEntries($of('by-category')['categories']))->toBe([$food->name => [300, 10000, 300, []]])
        ->and($of('by-category', ['type' => 'income'])['categories'])->toBe([])
        ->and(amountsOf($of('trend')['totals']))->toBe(['income' => 0, 'expense' => 300, 'net' => -300])
        // Whoever asks for it by name is shown it.
        ->and($of('by-category', ['filter' => ['category_id' => $lent->id]])['total']['amount'])->toBe(30600)
        ->and(amountsOf($of('trend', ['filter' => ['category_id' => $borrowed->id]])['totals']))->toBe(['income' => 8000, 'expense' => 0, 'net' => 8000]);
});
