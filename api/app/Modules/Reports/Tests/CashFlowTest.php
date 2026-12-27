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
    $this->totals = fn (array $query = [], $user = null) => array_values(amountsOf(($this->report)($query, $user)['totals']));
    $this->today = ['from' => '2026-03-01', 'to' => '2026-03-15'];
    // start, opened, income, expense, moved in, moved out, end
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('goes from bucket to bucket without a gap', function () {
    [$cash, $bank] = [($this->account)(1000), ($this->account)(500, '2026-02-10')];
    ($this->account)(-300, '2026-03-15', ['type' => 'credit_card']);
    Transactions::income($this->workspace, $cash, 40, ['occurred_on' => '2026-01-31']);
    Transactions::expense($this->workspace, $bank, 7, ['occurred_on' => '2026-02-28']);
    Transactions::transfer($this->workspace, $cash, $bank, 250, ['occurred_on' => '2026-02-20']);

    $report = ($this->report)(['from' => '2026-02-01', 'to' => '2026-03-15']);
    expect(array_map(fn (array $bucket) => [$bucket['from'], $bucket['to'], $bucket['is_partial'], ...array_values(amountsOf($bucket))], $report['buckets']))->toBe([
        ['2026-02-01', '2026-02-28', false, 1040, 500, 0, 7, 0, 0, 1533],
        ['2026-03-01', '2026-03-15', true, 1533, -300, 0, 0, 0, 0, 1233],
    ])->and(array_values(amountsOf($report['totals'])))->toBe([1040, 200, 0, 7, 0, 0, 1233])
        ->and($report)->toMatchArray(['is_converted' => false, 'missing_currencies' => []]);
});

it('ends today with the balances of the accounts, archived ones too', function () {
    [$cash, $bank] = [($this->account)(1000), ($this->account)(500, '2026-02-10')];
    Transactions::expense($this->workspace, $bank, 90, ['occurred_on' => '2025-06-01']);
    Transactions::transfer($this->workspace, $bank, $cash, 33);
    Tenants::as($this, $this->owner, $this->workspace)->postJson("/api/v1/accounts/{$bank->id}/archive")->assertOk();
    $balances = Tenants::as($this, $this->owner, $this->workspace)->getJson('/api/v1/accounts')->assertOk()->json('meta.totals.net.amount');
    foreach ([$this->today, [], ['from' => '2026-03-15', 'to' => '2026-03-15'], ['from' => '2022-01-01', 'to' => '2026-12-31', 'interval' => 'week']] as $period) {
        expect(($this->totals)($period)[6])->toBe($balances)->toBe(1410);
    }
    // Before anything was there.
    expect(($this->totals)(['from' => '2025-01-01', 'to' => '2025-05-31']))->toBe([0, 0, 0, 0, 0, 0, 0]);
});

it('shows moves to accounts outside it as numbers of their own', function () {
    [$cash, $bank] = [($this->account)(1000), ($this->account)()];
    Transactions::transfer($this->workspace, $cash, $bank, 250);
    Transactions::transfer($this->workspace, $bank, $cash, 50, ['occurred_on' => '2026-02-01']);
    expect(($this->totals)($this->today))->toBe([1000, 0, 0, 0, 0, 0, 1000])
        ->and(($this->totals)([...$this->today, 'account_id' => $cash->id]))->toBe([1050, 0, 0, 0, 0, 250, 800])
        ->and(($this->totals)([...$this->today, 'account_id' => $bank->id]))->toBe([-50, 0, 0, 0, 250, 0, 200]);
});

it('shows a move to a private account of somebody else, and nothing of that account', function () {
    $member = Tenants::member($this->workspace);
    [$shared, $secret] = [($this->account)(1000), ($this->account)(5000, '2026-03-02', ['visibility' => 'private'], $member)];
    Transactions::transfer($this->workspace, $shared, $secret, 250, as: $member);
    Transactions::expense($this->workspace, $secret, 7, as: $member);
    expect(($this->totals)($this->today))->toBe([1000, 0, 0, 0, 0, 250, 750])
        ->and(($this->totals)($this->today, $member))->toBe([1000, 5000, 0, 7, 0, 0, 5993]);

    // It is shared now: the same for everybody.
    Tenants::as($this, $member, $this->workspace)->patchJson("/api/v1/accounts/{$secret->id}", ['visibility' => 'workspace'])->assertOk();
    expect(($this->totals)($this->today))->toBe([1000, 5000, 0, 7, 0, 0, 5993]);
});

it('counts other currencies with what they were worth on their day', function () {
    Rates::feed('2026-01-01', ['EGP' => '40']);
    Rates::feed('2026-03-01', ['EGP' => '50']);
    [$dollars, $pounds] = [($this->account)(1000, data: ['currency' => 'USD']), ($this->account)(100000)];
    Transactions::expense($this->workspace, $dollars, 100);
    // Bought at a rate of their own: both sides are worth the pounds.
    Transactions::transfer($this->workspace, $pounds, $dollars, 5500, ['received' => Money::of(100, 'USD')]);
    $report = ($this->report)($this->today);
    expect(array_values(amountsOf($report['totals'])))->toBe([140000, 0, 0, 5000, 0, 0, 135000])->and($report['is_converted'])->toBeTrue()
        ->and(($this->totals)([...$this->today, 'account_id' => $dollars->id]))->toBe([40000, 0, 0, 5000, 5500, 0, 40500])
        ->and(($this->report)([...$this->today, 'account_id' => $pounds->id])['is_converted'])->toBeFalse();
    // The accounts say what is there now, at the rate of today: 1,000 dollars at 50 and not at 40.5.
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
    $seen = $isIncoming ? [0, 0, 0, 0, 5000000, 0, 5000000] : [0, 0, 0, 0, 0, 5000000, -5000000];
    $known = $isIncoming ? [0, 0, 0, 0, 4321000, 0, 4321000] : [0, 0, 0, 0, 0, 4321000, -4321000];
    foreach ([[], ['account_id' => $dollars->id]] as $filter) {
        expect(($this->totals)([...$this->today, ...$filter]))->toBe($seen);
        // Before the period it is in what the accounts had.
        expect(($this->totals)(['from' => '2026-03-16', 'to' => '2026-03-20', ...$filter])[0])->toBe($seen[6]);
    }
    expect(($this->totals)([...$this->today, 'account_id' => $dollars->id], $member))->toBe($known)
        ->and(json_encode(($this->report)($this->today)))->not->toContain('4321000');
})->with(['into the shared account' => [true], 'out of it' => [false]]);

it('names a currency without a rate, and only one the caller sees', function () {
    $member = Tenants::member($this->workspace);
    ($this->account)(700, data: ['currency' => 'USD']);
    ($this->account)(0, data: ['currency' => 'EUR']);
    ($this->account)(900, data: ['currency' => 'JPY', 'visibility' => 'private'], as: $member);
    ($this->account)(1000);
    expect(($this->report)($this->today))->toMatchArray(['missing_currencies' => ['USD'], 'is_converted' => true])
        ->and(($this->totals)($this->today)[6])->toBe(1000)
        ->and(($this->report)($this->today, $member)['missing_currencies'])->toBe(['JPY', 'USD'])
        // Nothing of it is in there yet.
        ->and(($this->report)(['from' => '2025-01-01', 'to' => '2025-01-31'])['missing_currencies'])->toBe([]);

    // Too large to convert is as good as no rate.
    Rates::feed('2026-01-01', ['EGP' => '50', 'JPY' => '150', 'EUR' => '0.8']);
    ($this->account)(AccountRules::MAX_AMOUNT, data: ['currency' => 'EUR']);
    ($this->account)(AccountRules::MAX_AMOUNT, data: ['currency' => 'EUR']);
    expect(($this->report)($this->today)['missing_currencies'])->toBe(['EUR'])->and(($this->totals)($this->today)[6])->toBe(36000);
});
