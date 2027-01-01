<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\ForecastContributors;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Scheduled\Actions\SkipOccurrence;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'forecast');
    $this->bank = Accounts::make($this->workspace, ['type' => 'bank', 'name' => 'Bank'], 4000000);
    $this->cash = Accounts::make($this->workspace, [], 625000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->safe = fn ($user = null): array => ($this->client)($user)->getJson('/api/v1/safe-to-spend')->assertOk()->assertContract()->json('data');
    /** The sums by group, in pounds and piastres as integers. */
    $this->groups = fn (array $data): array => array_combine(array_column($data['groups'], 'group'), array_map(fn (array $group) => [$group['amount']['amount'], $group['count']], $data['groups']));
});

it('answers the numbers of the screen', function () {
    $salary = monthly($this->workspace, $this->bank, 'Salary', 3200000, '2027-01-01', 'salary');
    monthly($this->workspace, $this->bank, 'Rent', 850000, '2026-12-25');
    monthly($this->workspace, $this->bank, 'Internet', 65000, '2026-12-14');
    monthly($this->workspace, $this->bank, 'Electricity', 120000, '2026-12-20', 'variable_bill');
    contributeLater(cardStatement('2026-12-28', 690000, 50000));
    owed($this->workspace, 'payable', 200000, '2026-12-30', 'Mona');
    // Somebody may pay late, so what is owed to us counts for nothing.
    owed($this->workspace, 'receivable', 900000, '2026-12-16');

    $data = ($this->safe)();
    expect(array_diff_key($data, ['coming_up' => 1]))->toBe([
        'amount' => money(2700000), 'in_accounts' => money(4625000), 'goes_out' => money(1925000),
        'groups' => [
            ['group' => 'bills', 'amount' => money(1035000), 'count' => 3],
            ['group' => 'card', 'amount' => money(690000), 'count' => 1],
            ['group' => 'dues', 'amount' => money(200000), 'count' => 1],
        ],
        'until' => ['on' => '2027-01-01', 'reason' => 'income', 'title' => 'Salary'],
        'days' => 20, 'per_day' => money(135000), 'missing_currencies' => [],
    ])->and(array_map(fn (array $one) => [$one['on'], $one['direction'], $one['title'], $one['amount']['amount'], $one['is_estimate']], $data['coming_up']))->toBe([
        ['2026-12-14', 'out', 'Internet', 65000, false],
        ['2026-12-16', 'in', 'Work', 900000, false],
        ['2026-12-20', 'out', 'Electricity', 120000, true],
        ['2026-12-25', 'out', 'Rent', 850000, false],
        ['2026-12-28', 'out', 'Nile Bank card', 690000, false],
    ])->and($data['coming_up'][0])->toMatchArray(['group' => 'bills', 'kind' => 'recurring_expense', 'account_id' => $this->bank->id, 'counts' => true, 'worth' => money(65000), 'planned_on' => '2026-12-14']);

    // With the least the card asks for.
    ($this->client)()->putJson('/api/v1/forecast/settings', ['card_payment' => 'minimum', 'with_goals' => false])->assertOk()->assertContract();
    expect(($this->safe)()['amount'])->toBe(money(3340000));
    expect($salary->title)->toBe('Salary');
});

it('lasts until the end of the month when no income repeats', function (string $now, int $days, string $until) {
    Carbon::setTestNow($now);
    // Money that comes in once is no payday, and neither is money someone owes.
    owed($this->workspace, 'receivable', 900000, '2026-12-31');
    Transactions::income($this->workspace, $this->bank, 500, ['occurred_on' => '2026-12-31', 'status' => 'pending']);
    expect(($this->safe)())->toMatchArray(['amount' => money(4625000), 'until' => ['on' => $until, 'reason' => 'month_end', 'title' => null], 'days' => $days, 'per_day' => money(intdiv(4625000, $days))]);
})->with([['2026-12-12 10:00:00', 20, '2026-12-31'], ['2026-12-31 10:00:00', 1, '2026-12-31']]);

it('is below zero when more goes out than there is', function () {
    monthly($this->workspace, $this->cash, 'Rent', 5000000, '2026-12-13');
    expect(($this->safe)())->toMatchArray(['amount' => money(-375000), 'per_day' => money(0), 'days' => 20]);
});

it('counts what goes out on the payday and waits for the one after today', function () {
    monthly($this->workspace, $this->bank, 'Salary', 100, '2026-12-12', 'salary', ['posting_mode' => 'auto']);
    monthly($this->workspace, $this->bank, 'Rent', 1000, '2027-01-12');
    monthly($this->workspace, $this->bank, 'Later', 7, '2027-01-13');
    expect(($this->safe)())->toMatchArray(['amount' => money(4625100 - 1000), 'until' => ['on' => '2027-01-12', 'reason' => 'income', 'title' => 'Salary'], 'days' => 31]);
});

it('counts what is late today, and nothing twice', function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $rent = monthly($this->workspace, $this->bank, 'Rent', 1000, '2026-12-05');
    monthly($this->workspace, $this->bank, 'Water', 30, '2026-12-08');
    $gym = monthly($this->workspace, $this->bank, 'Gym', 500, '2026-12-20');
    monthly($this->workspace, $this->bank, 'Net', 200, '2026-12-21');
    $due = owed($this->workspace, 'payable', 7000, '2026-12-06');
    owed($this->workspace, 'payable', 9999, null);
    Carbon::setTestNow('2026-12-12 10:00:00');
    Tenants::within($this->workspace, function () use ($gym, $due) {
        // Left out from now on.
        app(SkipOccurrence::class)->handle(occurrenceOf($this->workspace, $gym, '2026-12-20'));
        // A part of the due waits to be confirmed, and another one is only a draft.
        app(RecordDuePayment::class)->handle($due, ['account_id' => $this->cash->id, 'amount' => Money::of(3000, 'EGP'), 'occurred_on' => '2026-12-15', 'status' => 'pending']);
        app(RecordDuePayment::class)->handle($due, ['account_id' => $this->cash->id, 'amount' => Money::of(500, 'EGP'), 'occurred_on' => '2026-12-16', 'status' => 'draft']);
    }, as: $this->workspace->owner);
    // The scheduler makes a transaction that waits out of what is over.
    $this->artisan('scheduled:process --all')->assertSuccessful();
    Transactions::expense($this->workspace, $this->cash, 40, ['status' => 'pending', 'occurred_on' => '2026-12-13']);
    Transactions::expense($this->workspace, $this->cash, 60, ['status' => 'draft', 'occurred_on' => '2026-12-13']);

    $data = ($this->safe)();
    expect(($this->groups)($data))->toBe(['bills' => [1230, 3], 'dues' => [7000, 3], 'waiting' => [40, 1]])
        ->and(array_column($data['coming_up'], 'on'))->toBe(['2026-12-12', '2026-12-12', '2026-12-12', '2026-12-13', '2026-12-15'])
        ->and(array_column($data['coming_up'], 'planned_on'))->toBe(['2026-12-05', '2026-12-06', '2026-12-08', '2026-12-13', '2026-12-15'])
        ->and(array_column(array_column($data['coming_up'], 'record'), 'type'))->toBe(['transaction', 'due', 'transaction', 'transaction', 'transaction'])
        ->and($data['coming_up'][0])->toMatchArray(['title' => 'Rent', 'scheduled_item_id' => $rent->id]);

    // Recorded, it is in the balance and nowhere else.
    Tenants::within($this->workspace, fn () => app(ConfirmOccurrence::class)->handle(occurrenceOf($this->workspace, $rent, '2026-12-05')), as: $this->workspace->owner);
    expect(($this->safe)())->toMatchArray(['amount' => $data['amount'], 'in_accounts' => money(4624000)]);
});

it('knows the accounts that count, and the side of a transfer that matters', function () {
    $savings = Accounts::make($this->workspace, ['include_in_safe_to_spend' => false], 9000000);
    $archived = Accounts::make($this->workspace, [], 1);
    Tenants::within($this->workspace, fn () => $archived->forceFill(['is_archived' => true])->save());
    $transfer = fn ($from, $to, $amount) => Transactions::transfer($this->workspace, $from, $to, $amount, ['status' => 'pending', 'occurred_on' => '2026-12-14']);
    $transfer($this->bank, $this->cash, 11);
    $transfer($this->bank, $savings, 200);
    $transfer($savings, $this->cash, 3000);
    monthly($this->workspace, $savings, 'Club', 77, '2026-12-15');

    $data = ($this->safe)();
    expect($data['in_accounts'])->toBe(money(4625000))->and(($this->groups)($data))->toBe(['waiting' => [200, 1]])
        ->and(array_map(fn (array $one) => [$one['amount']['amount'], $one['direction'], $one['counts']], array_slice($data['coming_up'], 0, 3)))->toEqualCanonicalizing([[200, 'out', true], [3000, 'in', true], [77, 'out', false]]);
});

it('takes the rate of today, and names what has none', function () {
    Rates::feed('2026-12-12', ['EGP' => '50']);
    Features::enable($this->workspace, 'multi_currency');
    $usd = Accounts::make($this->workspace, ['currency' => 'USD'], 1000);
    Accounts::make($this->workspace, ['currency' => 'KWD'], 1000);
    monthly($this->workspace, $usd, 'Hosting', 300, '2026-12-20');
    owed($this->workspace, 'payable', 5, '2026-12-20', currency: 'SAR');
    $data = ($this->safe)();
    expect($data)->toMatchArray(['in_accounts' => money(4675000), 'goes_out' => money(15000), 'missing_currencies' => ['KWD', 'SAR']]);
    foreach (array_slice($data['coming_up'], 0, 2) as $one) {
        $one['amount']['currency'] === 'USD'
            ? expect([$one['worth'], $one['counts'], $one['amount']])->toBe([money(15000), true, money(300, 'USD')])
            : expect([$one['worth'], $one['counts'], $one['amount']])->toBe([null, false, money(5, 'SAR')]);
    }
});

it('puts aside for the goals only when the workspace wants it', function () {
    Features::enable($this->workspace, 'goals');
    monthly($this->workspace, $this->bank, 'Salary', 3200000, '2027-02-01', 'salary');
    // Three months with this one: 30,000 each.
    $goal = goalOf($this->workspace, 90000, ['target_on' => '2027-02-20']);
    goalOf($this->workspace, 500);
    expect(($this->safe)()['groups'])->toBe([]);

    ($this->client)()->putJson('/api/v1/forecast/settings', ['card_payment' => 'full', 'with_goals' => true])->assertOk()
        ->assertJsonPath('data', ['card_payment' => 'full', 'with_goals' => true, 'can' => ['update' => true]]);
    // This month's now, and those of January and of the day of the salary.
    expect(($this->groups)(($this->safe)()))->toBe(['goals' => [90000, 3]]);
    // What was put aside this month is not asked for again.
    putAside($this->workspace, $goal, 10000);
    expect(($this->groups)(($this->safe)()))->toBe(['goals' => [80000, 3]])
        ->and(array_column(array_column(($this->safe)()['coming_up'], 'amount'), 'amount'))->toContain(20000, 30000);
    putAside($this->workspace, $goal, 30000);
    expect(($this->groups)(($this->safe)()))->toBe(['goals' => [50000, 2]]);

    Features::disable($this->workspace, 'goals');
    expect(($this->safe)()['groups'])->toBe([]);
});

it('asks the contributor that a module names in its manifest, while the module is on and the member may see it', function () {
    $viewer = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Forecast only', ['forecast.view', 'accounts.view']));
    $class = contributeLater(cardStatement('2026-12-28', 690000));
    app()->forgetInstance(ForecastContributors::class);
    Features::register(Manifest::fromArray(['key' => 'cards_test', 'workspace_types' => ['personal', 'business'], 'requires' => ['tenancy'], 'forecast_contributor' => $class], base_path('cards_test'), 'Tests'));
    expect(($this->safe)()['groups'])->toBe([]);
    Features::enable($this->workspace, 'cards_test');
    expect(($this->groups)(($this->safe)()))->toBe(['card' => [690000, 1]])->and(($this->safe)($viewer)['groups'])->toBe([]);
});

it('tells a contributor for whom, for how long and how the card is paid', function () {
    $seen = null;
    contributeLater(function (Window $window) use (&$seen) {
        $seen = $window;

        return [];
    });
    ($this->safe)();
    expect((array) $seen)->toBe(['userId' => $this->workspace->owner_id, 'today' => '2026-12-12', 'until' => '2027-12-12', 'cardInFull' => true, 'withGoals' => false])
        ->and(Movement::GROUPS)->toHaveCount(8);
});

it('stays within a number that a client can hold', function () {
    $most = 9007199254740991;
    for ($i = 0; $i < 5; $i++) {
        contributeLater(fn () => array_map(fn (int $n) => new Movement('2026-12-13', Money::of(-$most, 'EGP'), Movement::CARD, 'card_statement', ['credit_card', (string) $n]), range(1, 2000)));
    }
    expect(abs(($this->safe)()['amount']['amount']))->toBeLessThanOrEqual($most);
});

it('counts a gameya by the direction of each day, and its turn is no payday', function () {
    Carbon::setTestNow('2026-12-12 10:00:00');
    monthly($this->workspace, $this->bank, 'With the neighbours', 200000, '2026-12-26', 'gameya', ['turn' => 2, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-12-26', 'total_occurrences' => 5]]);
    monthly($this->workspace, $this->bank, 'Salary', 2200000, '2027-02-20', 'salary');
    monthly($this->workspace, $this->bank, 'Sofa', 50000, '2026-12-20', 'installment', ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-12-20', 'total_occurrences' => 3]]);
    repeatingItem($this->workspace, $this->bank, ['kind' => 'loan', 'direction' => 'inflow', 'title' => 'Lent to Hany',
        'loan' => ['principal' => money(90000), 'annual_rate' => '0', 'method' => 'flat'], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-12-22', 'total_occurrences' => 3]]);

    $data = ($this->safe)();
    // Two of its payments until the salary, and nothing of the 10,000 that come in between.
    expect($data['until'])->toBe(['on' => '2027-02-20', 'reason' => 'income', 'title' => 'Salary'])
        ->and(($this->groups)($data))->toBe(['gameya' => [400000, 2], 'loans' => [150000, 3]])
        ->and(array_map(fn (array $one) => [$one['on'], $one['group'], $one['direction'], $one['amount']['amount']], $data['coming_up']))->toBe([
            ['2026-12-20', 'loans', 'out', 50000], ['2026-12-22', 'loans', 'in', 30000], ['2026-12-26', 'gameya', 'out', 200000], ['2027-01-20', 'loans', 'out', 50000], ['2027-01-22', 'loans', 'in', 30000],
        ]);
    $points = array_column(($this->client)()->getJson('/api/v1/forecast?months=2')->assertOk()->json('data.points'), 'balance', 'on');
    expect($points['2027-01-26']['amount'] - $points['2027-01-25']['amount'])->toBe(1000000 - 200000);

    // The same while the day waits as a transaction.
    Carbon::setTestNow('2027-01-26 10:00:00');
    $this->artisan('scheduled:process --all')->assertSuccessful();
    $coming = Tenants::within($this->workspace, fn () => array_filter(app(Ahead::class)->until('2027-01-31')->movements, fn (Movement $one) => $one->group === Movement::GAMEYA), as: $this->workspace->owner);
    expect(array_map(fn (Movement $one) => [$one->plannedOn, $one->amount->amount, $one->record[0], $one->isPayday], array_values($coming)))->toEqualCanonicalizing([
        ['2026-12-26', -200000, 'scheduled_occurrence', false], ['2027-01-26', -200000, 'transaction', false], ['2027-01-26', 1000000, 'transaction', false],
    ]);
});
