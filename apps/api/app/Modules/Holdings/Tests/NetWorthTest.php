<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\UpdateDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Support\Liabilities;
use App\Modules\Holdings\Support\Liability;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';
require_once __DIR__.'/../../PeopleLedger/Tests/Helpers.php';
require_once __DIR__.'/../../CreditCards/Tests/Helpers.php';

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'holdings');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->netWorth = fn ($user = null): array => ($this->client)($user)->getJson('/api/v1/net-worth')->assertOk()->assertContract()->json('data');
    $this->history = fn ($user = null, int $months = 12): array => ($this->client)($user)->getJson("/api/v1/net-worth/history?months={$months}")->assertOk()->assertContract()->json();
    $this->due = fn (array $data = [], int $amount = 500000, string $currency = 'EGP'): Due => Tenants::within($this->workspace, fn () => app(CreateDue::class)->handle([...dueData(contactOf($this->workspace, 'Hany')), 'direction' => 'payable', 'amount' => Money::of($amount, $currency), ...$data]), as: $this->workspace->owner);
});

it('is the figures of the screen', function () {
    Metals::own($this->workspace, '2026-10-15', 620000);
    foreach ([4000000, 500000, 100000, 25000] as $balance) {
        Accounts::make($this->workspace, openingBalance: $balance);
    }
    Accounts::make($this->workspace);
    $card = Accounts::make($this->workspace, ['type' => 'credit_card', 'name' => 'Credit card'], -840000);
    $car = holdingOf($this->workspace, ['worth' => Money::of(38000000, 'EGP')]);
    holdingOf($this->workspace, ['type' => 'certificate']);
    holdingOf($this->workspace, ['type' => 'gold']);
    $due = ($this->due)(['title' => 'Loan from Hany', 'due_on' => '2027-03-01']);
    ($this->due)(['direction' => 'receivable'], 390000);
    Features::enable($this->workspace, 'goals');
    app(Liabilities::class)->register('goals', 'goals.view', fn (string $userId, array $days): array => [new Liability('plan', 'Fridge', array_fill_keys($days, Money::of(1800000, 'EGP')), '2026-11-01', 9)]);

    $is = ($this->netWorth)();
    expect([$is['net'], $is['assets'], $is['liabilities']])->toBe([money(94285000), money(97425000), money(3140000)])
        ->and(array_map(fn (array $line) => [$line['kind'], $line['count'], $line['amount']['amount'], $line['holding']['name'] ?? null], $is['owns']))
        ->toBe([['vehicle', 1, 38000000, 'Car'], ['certificate', 1, 30000000, 'Car'], ['gold', 1, 24800000, 'Car'], ['accounts', 4, 4625000, null]])
        ->and($is['owns'][0]['holding']['id'])->toBe($car->id)
        ->and(array_map(fn (array $line) => [$line['kind'], $line['id'], $line['name'], $line['person'], $line['account_type'], $line['due_on'], $line['payments_left'], $line['amount']['amount']], $is['owes']))->toBe([
            ['goals', 'plan', 'Fridge', null, null, '2026-11-01', 9, 1800000],
            ['account', $card->id, 'Credit card', null, 'credit_card', null, null, 840000],
            ['due', $due->id, 'Loan from Hany', 'Hany', null, '2027-03-01', null, 500000],
        ])->and([$is['missing_currencies'], $is['without_price'], $is['leaves_out']])->toBe([[], [], []]);

    // Another holding of a type makes the line one of several.
    holdingOf($this->workspace, ['worth' => Money::of(1, 'EGP')]);
    expect(($this->netWorth)()['owns'][0])->toMatchArray(['count' => 2, 'amount' => money(38000001), 'holding' => null]);
    // What another module knows is asked only while it is on, and only for who may see it.
    $role = Tenants::role($this->workspace, 'Some', ['holdings.view']);
    $some = ($this->netWorth)(Tenants::member($this->workspace, $role));
    expect($some['owes'])->toBe([])->and($some['leaves_out'])->toBe(['accounts', 'dues', 'scheduled'])->and(array_column($some['owns'], 'kind'))->toBe(['vehicle', 'certificate', 'gold']);
    Features::disable($this->workspace, 'goals');
    expect(array_column(($this->netWorth)()['owes'], 'kind'))->toBe(['account', 'due']);
});

it('owes what is on the card and what its instalments keep, each once, and says by when', function () {
    Features::enable($this->workspace, 'credit_cards');
    $bank = Accounts::make($this->workspace, openingBalance: 4625000);
    // Of the 8,400 on the card, 6,900 are in the statement of September.
    $card = cardOf($this->workspace, ['statement_day' => 30, 'due_day' => 25], 690000, ['name' => 'Nile Bank card']);
    onCard($this->workspace, $card, -150000, '2026-10-05');
    $fridge = repeatingItem($this->workspace, $card, ['kind' => 'card_installment', 'title' => 'Fridge', 'amount' => money(200000), 'paid_before' => 3, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-10-20', 'total_occurrences' => 9]]);
    $due = ($this->due)(['title' => 'Loan from Hany', 'due_on' => '2026-12-01']);
    // Money that others owe is no part of it, and neither is a gam'eya, which is saving.
    repeatingItem($this->workspace, $bank, ['kind' => 'loan', 'direction' => 'inflow', 'title' => 'Lent', 'loan' => ['principal' => money(70000), 'annual_rate' => '0', 'method' => 'flat'], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-10-20', 'total_occurrences' => 2]]);
    repeatingItem($this->workspace, $bank, ['kind' => 'gameya', 'turn' => 1, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-10-20', 'total_occurrences' => 5]]);

    $lines = fn ($user = null): array => array_map(fn (array $line) => [$line['kind'], $line['id'], $line['name'], $line['due_on'], $line['payments_left'], $line['amount']['amount']], ($this->netWorth)($user)['owes']);
    expect($lines())->toBe([
        ['scheduled', $fridge->id, 'Fridge', '2026-10-20', 9, 1800000], ['account', $card->id, 'Nile Bank card', '2026-10-25', null, 840000], ['due', $due->id, 'Loan from Hany', '2026-12-01', null, 500000],
    ])->and(($this->netWorth)()['liabilities'])->toBe(money(3140000));

    // A payment goes from the instalments to the card, and nothing is owed twice or not at all on any day.
    $this->travelTo('2026-10-21 09:00:00');
    Tenants::within($this->workspace, fn () => app(ConfirmOccurrence::class)->handle(occurrenceOf($this->workspace, $fridge, '2026-10-20')), as: $this->workspace->owner);
    expect($lines()[0])->toBe(['scheduled', $fridge->id, 'Fridge', '2026-11-20', 8, 1600000])->and($lines()[1][5])->toBe(1040000)->and(($this->netWorth)()['liabilities'])->toBe(money(3140000));
    Transactions::transfer($this->workspace, $bank, $card, 690000, ['occurred_on' => '2026-10-21']);
    // The statement is paid, and nobody knows the day of the next one yet.
    expect($lines()[1])->toBe(['due', $due->id, 'Loan from Hany', '2026-12-01', null, 500000])->and($lines()[2])->toBe(['account', $card->id, 'Nile Bank card', null, null, 350000]);

    // Who may see less is told what is missing, and an item of a module that is off is not there.
    $some = ($this->netWorth)(Tenants::member($this->workspace, Tenants::role($this->workspace, 'Some', ['holdings.view', 'accounts.view'])));
    expect(array_column($some['owes'], 'kind'))->toBe(['account'])->and($some['leaves_out'])->toBe(['dues', 'scheduled']);
    Features::disable($this->workspace, 'credit_cards');
    Features::disable($this->workspace, 'planning', 'forecast', 'calendar', 'scheduled');
    expect(array_column($lines(), 0))->toBe(['due', 'account'])->and(($this->netWorth)()['leaves_out'])->toBe([]);
});

it('tells nobody of a loan in a private account', function () {
    $member = Tenants::member($this->workspace);
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], 0, $member);
    $before = [($this->netWorth)(), ($this->history)()];
    $loan = repeatingItem($this->workspace, $mine, borrowed($mine, ['title' => 'Secret loan', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-11-15', 'total_occurrences' => 3]]), $member);
    expect([($this->netWorth)(), ($this->history)()])->toBe($before)
        ->and(($this->netWorth)($member)['owes'])->toHaveCount(1)->and(($this->netWorth)($member)['owes'][0])->toMatchArray(['id' => $loan->id, 'amount' => money(100000), 'payments_left' => 3]);
});

it('is empty, and not broken, in an empty workspace', function () {
    expect(($this->netWorth)())->toMatchArray(['net' => money(0), 'owns' => [], 'owes' => [], 'change' => null])
        ->and(($this->history)()['data'])->toBe([['on' => '2026-10-15', 'net' => money(0), 'assets' => money(0), 'liabilities' => money(0)]]);
});

it('compares with a year ago, as far back as there was something', function () {
    $account = Accounts::make($this->workspace, ['opening_on' => '2025-03-01'], 100000);
    Transactions::income($this->workspace, $account, 50000, ['occurred_on' => '2025-10-16']);
    Transactions::expense($this->workspace, $account, 20000, ['occurred_on' => '2026-09-15']);
    $car = holdingOf($this->workspace, ['purchased_on' => '2026-01-20', 'purchase_amount' => Money::of(90000, 'EGP')]);
    valueHolding($this->workspace, $car, 80000, '2026-06-30');

    expect(($this->netWorth)())->toMatchArray(['net' => money(230000), 'change' => ['amount' => money(130000), 'since' => '2025-10-15']]);
    $points = collect(($this->history)()['data'])->pluck('net.amount', 'on')->all();
    expect($points)->toBe([
        '2025-10-15' => 100000, '2025-11-15' => 150000, '2025-12-15' => 150000, '2026-01-15' => 150000, '2026-02-15' => 240000, '2026-03-15' => 240000, '2026-04-15' => 240000,
        '2026-05-15' => 240000, '2026-06-15' => 240000, '2026-07-15' => 230000, '2026-08-15' => 230000, '2026-09-15' => 210000, '2026-10-15' => 230000,
    ]);
    expect(array_column(($this->history)(months: 60)['data'], 'on')[0])->toBe('2025-03-15')->and(($this->history)(months: 1)['data'])->toHaveCount(2);
    // The widget says the same.
    expect(widgetFor($this, $this->workspace, $this->workspace->owner, 'net_worth'))->toBe([
        'net' => money(230000), 'assets' => money(230000), 'liabilities' => money(0), 'change' => ['amount' => money(130000), 'since' => '2025-10-15'],
        'points' => ($this->history)()['data'], 'missing_currencies' => [], 'without_price' => [],
    ]);
    // Sold: from that day on it does not count.
    changeHolding($this->workspace, $car, ['is_archived' => true, 'ended_on' => '2026-08-15']);
    expect(collect(($this->history)()['data'])->pluck('net.amount', 'on')->all())->toMatchArray(['2026-07-15' => 230000, '2026-08-15' => 150000, '2026-10-15' => 130000]);
});

it('has nothing to compare with when a year ago nothing was written down', function () {
    Accounts::make($this->workspace, ['opening_on' => '2025-10-16'], 100000);
    expect(($this->netWorth)()['change'])->toBeNull()->and(($this->history)()['data'])->toHaveCount(12);
});

it('counts a due until it is paid, in the past too', function () {
    $this->travelTo('2026-06-01 09:00:00');
    $account = Accounts::make($this->workspace, ['opening_on' => '2026-01-01'], 1000000);
    $due = ($this->due)();
    $cancelled = ($this->due)();
    Tenants::within($this->workspace, fn () => app(UpdateDue::class)->handle($cancelled, ['is_cancelled' => true]), as: $this->workspace->owner);
    $this->travelTo('2026-10-15 09:00:00');
    $pay = fn (int $amount, string $on) => ($this->client)()->postJson("/api/v1/dues/{$due->id}/settle", ['account_id' => $account->id, 'amount' => money($amount), 'occurred_on' => $on])->assertCreated()->json('data.payments');
    $pay(200000, '2026-07-20');
    $points = fn () => collect(($this->history)()['data'])->pluck('liabilities.amount', 'on')->all();
    expect($points())->toMatchArray(['2026-05-15' => 0, '2026-06-15' => 500000, '2026-07-15' => 500000, '2026-08-15' => 300000, '2026-10-15' => 300000]);
    $pay(300000, '2026-09-20');
    expect($points())->toMatchArray(['2026-06-15' => 500000, '2026-09-15' => 300000, '2026-10-15' => 0])->and(($this->netWorth)()['owes'])->toBe([]);
});

it('puts the smaller dues together', function () {
    $contact = contactOf($this->workspace);
    foreach (range(1, 23) as $number) {
        ($this->due)(['contact_id' => $contact->id], $number * 100);
    }
    $owes = ($this->netWorth)()['owes'];
    expect($owes)->toHaveCount(21)->and($owes[0]['amount'])->toBe(money(2300))->and($owes[20])->toMatchArray(['kind' => 'more', 'count' => 3, 'amount' => money(600), 'id' => null]);
});

it('converts at the rate of each day and names what it cannot', function () {
    Rates::feed('2025-10-01', ['EGP' => '40']);
    Rates::feed('2026-10-01', ['EGP' => '50']);
    Accounts::make($this->workspace, ['currency' => 'USD', 'opening_on' => '2025-01-01'], 1000);
    Accounts::make($this->workspace, ['opening_on' => '2025-01-01'], 500);
    expect(($this->netWorth)())->toMatchArray(['net' => money(50500), 'change' => ['amount' => money(10000), 'since' => '2025-10-15']]);
    ($this->due)([], 700, 'GBP');
    holdingOf($this->workspace, ['worth' => Money::of(5, 'KWD')]);
    $gold = holdingOf($this->workspace, ['type' => 'gold', 'name' => 'Ring']);
    expect(($this->netWorth)())->toMatchArray(['net' => money(50500), 'change' => null, 'missing_currencies' => ['GBP', 'KWD'], 'without_price' => [['id' => $gold->id, 'name' => 'Ring']]])
        ->and(($this->history)()['meta'])->toBe(['currency' => 'EGP', 'missing_currencies' => ['GBP', 'KWD'], 'without_price' => [['id' => $gold->id, 'name' => 'Ring']]]);
});

it('uses the day it is in the workspace', function () {
    $this->travelTo('2026-10-15 22:30:00');
    expect(($this->netWorth)()['on'])->toBe('2026-10-16');
});

it('owes borrowed money from the day it came in', function () {
    $account = Accounts::make($this->workspace, ['opening_on' => '2026-01-01'], 100000);
    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private', 'opening_on' => '2026-01-01'], 0, $member);
    loanOf($this->workspace, contactOf($this->workspace), $account, 30000, 'borrowed', ['occurred_on' => '2026-06-10']);
    loanOf($this->workspace, contactOf($this->workspace), $hidden, 4000, 'borrowed', ['occurred_on' => '2026-07-10'], $member);
    $net = fn ($user = null): array => collect(($this->history)($user)['data'])->pluck('net.amount', 'on')->only(['2026-05-15', '2026-06-15', '2026-07-15', '2026-10-15'])->all();
    expect($net($member))->toBe(['2026-05-15' => 100000, '2026-06-15' => 100000, '2026-07-15' => 100000, '2026-10-15' => 100000])
        // The others do not see that money, only the due, from the day it was written down.
        ->and($net())->toBe(['2026-05-15' => 100000, '2026-06-15' => 100000, '2026-07-15' => 100000, '2026-10-15' => 96000]);
});

it('says which gold is not in the chart', function () {
    $gold = holdingOf($this->workspace, ['type' => 'gold', 'name' => 'Ring', 'purchased_on' => '2026-05-01']);
    $ring = [['id' => $gold->id, 'name' => 'Ring']];
    expect(($this->history)()['meta']['without_price'])->toBe($ring)->and(widgetFor($this, $this->workspace, $this->workspace->owner, 'net_worth')['without_price'])->toBe($ring);
    Metals::own($this->workspace, '2026-09-01', 620000);
    expect(($this->history)()['meta']['without_price'])->toBe([]);
});

it('goes back from another day than today', function () {
    Accounts::make($this->workspace, ['opening_on' => '2026-08-01'], 100000);
    $points = fn (string $query) => ($this->client)()->getJson("/api/v1/net-worth/history?{$query}");
    expect($points('months=1&until=2026-09-30')->assertOk()->assertContract()->json('data.*.on'))->toBe(['2026-08-30', '2026-09-30'])
        ->and($points('until=2026-07-31')->assertOk()->json('data'))->toBe([['on' => '2026-07-31', 'net' => money(0), 'assets' => money(0), 'liabilities' => money(0)]]);
    foreach (['2026-10-16', 'yesterday'] as $day) {
        $points("until={$day}")->assertApiError(422, 'validation_failed');
    }
});
