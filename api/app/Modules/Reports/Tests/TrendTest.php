<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->account = Accounts::make($this->workspace);
    $this->report = fn (array $query = []) => reportFor($this, $this->workspace, $this->workspace->owner, 'trend', $query);
    $this->buckets = fn (array $query) => array_map(fn (array $bucket) => [$bucket['from'], $bucket['to'], $bucket['is_partial'], ...array_values(amountsOf($bucket))], ($this->report)($query)['buckets']);
});

it('has a bucket for each month, with zeros for an empty one', function () {
    Transactions::income($this->workspace, $this->account, 5000, ['occurred_on' => '2025-12-31']);
    Transactions::expense($this->workspace, $this->account, 700, ['occurred_on' => '2026-01-01']);
    Transactions::expense($this->workspace, $this->account, 50, ['occurred_on' => '2026-03-15']);
    Transactions::expense($this->workspace, $this->account, 999, ['occurred_on' => '2025-12-14']);
    Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 7777);
    $query = ['from' => '2025-12-15', 'to' => '2026-03-31'];
    expect(($this->buckets)($query))->toBe([
        ['2025-12-15', '2025-12-31', true, 5000, 0, 5000],
        ['2026-01-01', '2026-01-31', false, 0, 700, -700],
        ['2026-02-01', '2026-02-28', false, 0, 0, 0],
        ['2026-03-01', '2026-03-31', false, 0, 50, -50],
    ])->and(($this->report)($query)['totals'])->toBe(['income' => money(5000), 'expense' => money(750), 'net' => money(4250)]);
});

it('starts a week on Saturday and cuts the first and the last', function () {
    foreach (['2026-03-06' => 1, '2026-03-07' => 10, '2026-03-13' => 100, '2026-03-14' => 1000] as $day => $amount) {
        Transactions::expense($this->workspace, $this->account, $amount, ['occurred_on' => $day]);
    }
    expect(($this->buckets)(['from' => '2026-03-05', 'to' => '2026-03-15', 'interval' => 'week']))->toBe([
        ['2026-03-05', '2026-03-06', true, 0, 1, -1], ['2026-03-07', '2026-03-13', false, 0, 110, -110], ['2026-03-14', '2026-03-15', true, 0, 1000, -1000],
    ]);
});

it('counts only the lines of a category, or one type', function () {
    $food = categoryOf($this->workspace);
    $out = categoryOf($this->workspace, 'Restaurants', parent: $food);
    Transactions::expense($this->workspace, $this->account, 1000, ['lines' => [['category_id' => $out->id, 'amount' => Money::of(300, 'EGP')], ['amount' => Money::of(700, 'EGP')]]]);
    Transactions::income($this->workspace, $this->account, 5000);
    $totals = fn (array $query) => array_values(amountsOf(($this->report)($query)['totals']));
    expect($totals([]))->toBe([5000, 1000, 4000])->and($totals(['filter' => ['type' => 'expense']]))->toBe([0, 1000, -1000])->and($totals(['filter' => ['type' => 'income']]))->toBe([5000, 0, 5000])
        ->and($totals(['filter' => ['category_id' => $food->id]]))->toBe([0, 300, -300]);
});
