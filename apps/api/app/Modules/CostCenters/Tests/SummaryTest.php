<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2027-01-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'cost_centers');
    $this->account = Accounts::make($this->workspace);
    $this->car = carOf($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->summary = fn (string $query = '', $user = null) => ($this->client)($user)->getJson("/api/v1/cost-centers/{$this->car->id}/summary{$query}")->assertOk()->assertContract()->json('data');
    $this->spend = fn (int $amount, string $day, array $line = [], array $data = [], $account = null, $as = null) => Transactions::expense($this->workspace, $account ?? $this->account, $amount, ['occurred_on' => $day, 'lines' => [['cost_center_id' => $this->car->id, ...$line]], ...$data], $as);
    $this->fill = fn (string $day, int $odometer, string $litres, int $cost, $account = null, $as = null) => fuelLogOf($this->workspace, $this->car, [
        'logged_on' => $day, 'odometer' => $odometer, 'fuel_liters' => $litres, 'is_full_tank' => true, 'amount' => Money::of($cost, 'EGP'), 'account_id' => ($account ?? $this->account)->id,
    ], $as);
});

it('has everything of the screen in one answer', function () {
    ($this->fill)('2026-12-28', 90250, '40', 60000);
    ($this->fill)('2027-01-10', 90750, '42', 63000);
    $repairs = categoryOf($this->workspace, 'Repairs');
    ($this->spend)(740000, '2027-01-03', ['category_id' => $repairs->id]);
    ($this->spend)(100, '2027-01-03', ['category_id' => $repairs->id]);
    ($this->spend)(5, '2027-01-04');
    Transactions::expense($this->workspace, $this->account, 999, ['occurred_on' => '2027-01-03']);
    $oil = reminderOf($this->workspace, $this->car, ['title' => 'Oil change', 'due_on' => null, 'due_odometer' => 92000, 'repeat_distance' => 5000]);
    $licence = reminderOf($this->workspace, $this->car, ['title' => 'Licence renewal', 'due_on' => '2027-03-03']);
    reminderOf($this->workspace, $this->car, ['title' => 'Insurance', 'due_on' => '2027-03-10', 'amount' => Money::of(1800000, 'EGP')]);

    $summary = ($this->summary)();
    expect($summary['cost_center'])->toMatchArray(['id' => $this->car->id, 'odometer' => ['value' => 90750, 'logged_on' => '2027-01-10']])
        ->and([$summary['period'], $summary['cost'], $summary['months'], $summary['average_per_month']])->toBe([['from' => '2027-01-01', 'to' => '2027-12-31'], money(803105), 1, money(60000)])
        ->and(array_map(fn (array $entry) => [$entry['category']['name'] ?? null, $entry['amount']['amount']], $summary['categories']))->toBe([['Repairs', 740100], ['Fuel', 63000], [null, 5]])
        ->and($summary['fuel'])->toBe(['distance' => 500, 'per_100_km' => '8.4', 'per_100_km_missing' => null, 'cost_per_km' => money(126), 'cost_per_km_missing' => null])
        ->and(array_map(fn (array $reminder) => [$reminder['title'], $reminder['state'], $reminder['days_left'], $reminder['distance_left'], $reminder['amount']], $summary['reminders']))
        ->toBe([['Oil change', 'coming', null, 1250, null], ['Licence renewal', 'coming', 50, null, null], ['Insurance', 'coming', 57, null, money(1800000)]])
        ->and(array_map(fn (array $log) => [$log['logged_on'], $log['fuel_liters'], $log['odometer'], $log['expense']['amount']['amount']], $summary['fuel_logs']))->toBe([['2027-01-10', '42', 90750, 63000], ['2026-12-28', '40', 90250, 60000]]);

    // An older one is not on the screen, nor is one without fuel.
    fuelLogOf($this->workspace, $this->car, ['odometer' => 90760, 'fuel_liters' => null]);
    foreach (range(1, 5) as $number) {
        ($this->fill)('2027-01-12', 90760 + $number, '1', 1);
    }
    expect(array_column(($this->summary)()['fuel_logs'], 'odometer'))->toBe([90765, 90764, 90763, 90762, 90761]);
});

it('says what there is not', function () {
    expect(($this->summary)())->toMatchArray([
        'cost' => money(0), 'months' => 0, 'average_per_month' => null, 'categories' => [], 'reminders' => [], 'fuel_logs' => [],
        'fuel' => ['distance' => 0, 'per_100_km' => null, 'per_100_km_missing' => 'too_few_full_tanks', 'cost_per_km' => null, 'cost_per_km_missing' => 'too_few_full_tanks'],
    ]);
});

it('takes any period', function (string $query, int $cost) {
    foreach (['2026-10-31' => 100, '2026-11-01' => 200, '2026-12-31' => 400, '2027-01-01' => 800] as $day => $amount) {
        ($this->spend)($amount, $day);
    }
    $summary = ($this->summary)($query);
    // The average is of the same months whatever is asked for: October to December.
    expect([$summary['cost']['amount'], $summary['months'], $summary['average_per_month']])->toBe([$cost, 3, money(233)]);
})->with([
    'this year' => ['', 800],
    'last year' => ['?from=2026-01-01&to=2026-12-31', 700],
    'over the end of a year' => ['?from=2026-11-01&to=2027-06-30', 1400],
    'one day' => ['?from=2026-12-31&to=2026-12-31', 400],
    'the last day of a month to the first of the next' => ['?from=2026-10-31&to=2026-11-01', 300],
    'what has not come' => ['?from=2027-02-01&to=2027-03-31', 0],
]);

it('averages over whole months that are over, at most twelve, from the first with an expense', function () {
    $of = function (string $today): array {
        Carbon::setTestNow("{$today} 10:00:00");
        $summary = ($this->summary)();

        return [$summary['months'], $summary['average_per_month']['amount'] ?? null];
    };
    ($this->spend)(300, '2027-01-02');
    expect($of('2027-01-31'))->toBe([0, null])->and($of('2027-02-01'))->toBe([1, 300])->and($of('2027-03-01'))->toBe([2, 150]);
    Carbon::setTestNow('2027-03-15 10:00:00');
    ($this->spend)(900, '2027-03-15');
    expect($of('2027-03-31'))->toBe([2, 150])->and($of('2027-04-01'))->toBe([3, 400])->and($of('2028-01-31'))->toBe([12, 100])
        // January 2027 is more than twelve months ago, and nothing before March counts then.
        ->and($of('2028-02-01'))->toBe([11, 82]);
});

it('refuses a period that is none', function (string $query, string $field) {
    ($this->client)()->getJson("/api/v1/cost-centers/{$this->car->id}/summary?{$query}")->assertValidationFailed([$field])->assertContract();
})->with([['from=2027-01-01', 'to'], ['to=2027-01-01', 'from'], ['from=2027-01-02&to=2027-01-01', 'to'], ['from=2027-02-30&to=2027-03-01', 'from'], ['from=x&to=2027-03-01', 'from']]);

it('begins the year where the workspace is', function () {
    ($this->spend)(5, '2026-12-31');
    Carbon::setTestNow('2026-12-31 21:59:00');
    expect(($this->summary)()['period']['from'])->toBe('2026-01-01');
    Carbon::setTestNow('2026-12-31 22:01:00');
    expect(($this->summary)()['period']['from'])->toBe('2027-01-01');
});

it('counts in the base currency, only what is posted, and no income', function () {
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD']);
    Transactions::expense($this->workspace, $dollars, 100, ['amount' => Money::of(100, 'USD'), 'occurred_on' => '2027-01-02', 'fx_typed' => ['rate' => '50', 'per' => 'USD'], 'lines' => [['cost_center_id' => $this->car->id]]]);
    ($this->spend)(300, '2027-01-02', data: ['status' => 'draft']);
    Transactions::income($this->workspace, $this->account, 400, ['occurred_on' => '2027-01-02', 'lines' => [['cost_center_id' => $this->car->id]]]);
    expect(($this->summary)()['cost'])->toBe(money(5000));
});

it('gives each member what they see', function () {
    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $secret = Tenants::within($this->workspace, fn () => Category::query()->create(['kind' => 'expense', 'name' => 'Secret trips']), as: $member);
    ($this->fill)('2027-01-01', 1000, '40', 100);
    ($this->fill)('2027-01-03', 1500, '40', 500);
    // 600 km more, of which only one of them knows the price.
    ($this->fill)('2027-01-05', 2100, '59', 6000, $hidden, $member);
    ($this->spend)(70, '2027-01-05', ['category_id' => $secret->id], account: $hidden, as: $member);

    $theirs = ($this->summary)(user: $member);
    $ours = ($this->summary)();
    expect([$theirs['cost'], $ours['cost']])->toBe([money(6670), money(600)])
        ->and(array_column($theirs['fuel_logs'], 'expense')[0]['amount'])->toBe(money(6000))->and(array_column($ours['fuel_logs'], 'expense')[0])->toBeNull()
        // The litres are everybody's: 99 for 1,100 km. The cost is of the 500 km they know the money of, and of all.
        ->and($ours['fuel'])->toBe(['distance' => 1100, 'per_100_km' => '9.0', 'per_100_km_missing' => null, 'cost_per_km' => money(1), 'cost_per_km_missing' => null])
        ->and($theirs['fuel'])->toBe([...$ours['fuel'], 'cost_per_km' => money(6)])
        ->and(json_encode($ours))->not->toContain('Secret trips')->not->toContain('6000')->not->toContain($hidden->id);
});

it('counts only the fuel of an expense for more than fuel', function () {
    $fuel = Tenants::within($this->workspace, fn () => Category::query()->where('default_key', 'fuel')->firstOrFail()->id);
    $diesel = Tenants::within($this->workspace, fn () => Category::query()->create(['kind' => 'expense', 'name' => 'Diesel', 'parent_id' => $fuel])->id);
    $wash = categoryOf($this->workspace, 'Car wash')->id;
    $fill = function (string $day, int $odometer, array $lines) {
        $lines = array_map(fn (array $line) => ['category_id' => $line[0], 'amount' => Money::of($line[1], 'EGP'), 'cost_center_id' => $this->car->id], $lines);
        $expense = Transactions::expense($this->workspace, $this->account, array_sum(array_map(fn (array $line) => $line['amount']->amount, $lines)), ['occurred_on' => $day, 'lines' => $lines]);

        return fuelLogOf($this->workspace, $this->car, ['logged_on' => $day, 'odometer' => $odometer, 'is_full_tank' => true, 'transaction_id' => $expense->id]);
    };
    $fill('2027-01-01', 1000, [[$fuel, 1]]);
    $fill('2027-01-02', 1100, [[$fuel, 500], [$diesel, 200], [$wash, 9000]]);
    expect(($this->summary)()['fuel']['cost_per_km'])->toBe(money(7));
    // Without that category nobody knows which of them it was.
    $fill('2027-01-03', 1200, [[$wash, 1000], [null, 300]]);
    expect(($this->summary)()['fuel']['cost_per_km'])->toBe(money(10));
});

it('takes the fills of one day in the order they were written down', function () {
    $fill = fn (string $litres, ?int $odometer, string $day = '2027-01-05') => fuelLogOf($this->workspace, $this->car, ['logged_on' => $day, 'odometer' => $odometer, 'fuel_liters' => $litres, 'is_full_tank' => $odometer !== null]);
    $fill('40', 1000, '2027-01-02');
    $fill('10', null);
    $fill('20', 1300);
    $fill('90', null);
    // 30 litres for 300 km. The 90 are for the way that comes.
    expect(($this->summary)()['fuel'])->toMatchArray(['distance' => 300, 'per_100_km' => '10.0']);

    // Two of one day that were written down the wrong way round still go forward.
    $fill('9', 1500, '2027-01-07');
    $fill('11', 1400, '2027-01-07');
    expect(($this->summary)()['fuel'])->toMatchArray(['distance' => 500, 'per_100_km' => '28.0']);
});
