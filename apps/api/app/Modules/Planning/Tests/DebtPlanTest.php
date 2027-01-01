<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CreditCards\Actions\RecordSuggestion;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Forecast/Tests/Helpers.php';
require_once __DIR__.'/../../CreditCards/Tests/Helpers.php';

// PayoffTest works the months out by hand. Here it is who sees what, and that each debt comes in as its own module has it.
beforeEach(function () {
    Carbon::setTestNow('2027-01-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'planning', 'credit_cards');
    $this->bank = Accounts::make($this->workspace, ['name' => 'Bank'], 5000000);
    $this->ask = fn (string $query = '', $user = null, $workspace = null) => Tenants::as($this, $user ?? $this->workspace->owner, $workspace ?? $this->workspace)->getJson("/api/v1/debt-plan{$query}");
    $this->plan = fn (string $query = '', $user = null): array => ($this->ask)($query, $user)->assertOk()->assertContract()->json('data');
    /** 1,000 on a card with a statement of 31 December, at 2% a month and at least 10%. */
    $this->card = function (int $owes = 100000, array $terms = [], array $account = [], $as = null) {
        $card = cardOf($this->workspace, ['statement_day' => 31, 'due_day' => 25, 'min_payment_percent' => '10', 'monthly_interest_rate' => '2', ...$terms], $owes, ['name' => 'Gold card', ...$account], $as);
        closeCards($this->workspace);

        return $card;
    };
    $this->parts = fn (string $title, int $amount, int $count, array $data = [], $account = null, $by = null) => monthly($this->workspace, $account ?? $this->bank, $title, $amount, '2027-01-20', $data['kind'] ?? 'installment', [
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-20', 'total_occurrences' => $count], ...$data,
    ], $by);
    $this->names = fn (array $data): array => array_column($data['debts'], 'name');
    $this->ends = fn (array $data): array => array_column($data['debts'], 'ends_on', 'name');
});

it('has both orders, with what each costs', function () {
    $card = ($this->card)();
    $fridge = ($this->parts)('Fridge', 30000, 3);

    $data = ($this->plan)('?extra=40000');
    expect($data)->toEqual([
        'method' => 'avalanche', 'extra' => money(40000), 'starts_on' => '2027-01', 'ends_on' => '2027-03', 'owed' => money(190000),
        'interest' => money(1020), 'interest_of_least' => money(10216), 'kept' => money(10216 - 1020),
        'first' => ['record' => ['type' => 'credit_card', 'id' => $card->id], 'reason' => 'most_expensive'],
        'debts' => [
            ['record' => ['type' => 'credit_card', 'id' => $card->id], 'kind' => 'card', 'name' => 'Gold card', 'contact_name' => null, 'left' => money(100000), 'rate' => ['percent' => '2', 'per' => 'month', 'method' => null], 'ends_on' => '2027-03', 'problem' => null],
            ['record' => ['type' => 'scheduled_item', 'id' => $fridge->id], 'kind' => 'installment', 'name' => 'Fridge', 'contact_name' => null, 'left' => money(90000), 'rate' => null, 'ends_on' => '2027-03', 'problem' => null],
        ],
        'without_rate' => [], 'leaves_out' => [],
    ]);

    $smallest = ($this->plan)('?extra=40000&method=snowball');
    expect(($this->ends)($smallest))->toBe(['Fridge' => '2027-02', 'Gold card' => '2027-03'])
        ->and([$smallest['interest'], $smallest['interest_of_least'], $smallest['first']])->toBe([money(2636), money(10216), ['record' => ['type' => 'scheduled_item', 'id' => $fridge->id], 'reason' => 'smallest']])
        ->and(($this->plan)())->toMatchArray(['method' => 'avalanche', 'extra' => money(0), 'ends_on' => '2027-05', 'interest' => money(1800 + 1636 + 1469 + 698)])
        // Looking stores nothing.
        ->and(DB::table('activity_log')->where('action', 'like', '%debt%')->count())->toBe(0);
});

it('takes each debt as its module has it, and each once', function () {
    $card = ($this->card)();
    // 300 were bought since the statement: they are owed, and have no interest in January. 20 are paid.
    onCard($this->workspace, $card, -30000, '2027-01-10');
    onCard($this->workspace, $card, 2000, '2027-01-11');
    // The instalments of a card are not on it yet. The fee of the bank is no debt, and costs.
    ($this->parts)('Phone', 50000, 4, ['kind' => 'card_installment', 'fee' => money(700)], $card);
    monthly($this->workspace, $this->bank, 'Car', 0, '2027-01-20', 'loan', ['loan' => ['principal' => money(100000), 'annual_rate' => '12', 'method' => 'reducing'], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-20', 'total_occurrences' => 3]]);
    // 10% on the whole for two years is 19.2% of what is really owed: 20.00 on 24 x (2,400 + 100) / 2, twelve times a year.
    monthly($this->workspace, $this->bank, 'Kitchen', 0, '2027-01-20', 'loan', ['loan' => ['principal' => money(240000), 'annual_rate' => '10', 'method' => 'flat'], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-20', 'total_occurrences' => 24]]);
    owed($this->workspace, 'payable', 500000, '2027-05-20', 'Loan from Hany');
    owed($this->workspace, 'payable', 7000, null, 'For the lunch');
    // None of these is a debt: what comes in, saving, a bill, and what is paid already.
    owed($this->workspace, 'receivable', 900000, '2027-02-01');
    monthly($this->workspace, $this->bank, 'Lent', 0, '2027-01-20', 'loan', ['direction' => 'inflow', 'loan' => ['principal' => money(100000), 'annual_rate' => '0', 'method' => 'flat'], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-20', 'total_occurrences' => 3]]);
    ($this->parts)("Gam'eya", 20000, 10, ['kind' => 'gameya', 'turn' => 4]);
    monthly($this->workspace, $this->bank, 'Rent', 900000, '2027-01-20');
    DB::table('dues')->where('title', 'For the lunch')->update(['kind' => 'other']);
    Tenants::within($this->workspace, fn () => DB::table('dues')->insert(array_diff_key([...(array) DB::table('dues')->where('title', 'For the lunch')->first(), 'id' => '01jb0000000000000000000001', 'title' => 'Bill', 'kind' => 'vendor_bill'], ['due_sort' => 1])));
    cardOf($this->workspace, [], 0, ['name' => 'Empty card']);

    $data = ($this->plan)();
    expect(array_map(fn (array $debt): array => [$debt['name'], $debt['kind'], $debt['left']['amount'], $debt['rate'], $debt['ends_on']], $data['debts']))->toBe([
        ['Gold card', 'card', 128000, ['percent' => '2', 'per' => 'month', 'method' => null], $data['debts'][0]['ends_on']],
        ['Car', 'loan', 100000, ['percent' => '12', 'per' => 'year', 'method' => 'reducing'], '2027-03'],
        ['Kitchen', 'loan', 240000, ['percent' => '10', 'per' => 'year', 'method' => 'flat'], $data['debts'][2]['ends_on']],
        ['For the lunch', 'other', 7000, null, $data['debts'][3]['ends_on']],
        ['Phone', 'card_installment', 200000, null, '2027-04'],
        ['Loan from Hany', 'borrowed', 500000, null, '2027-05'],
    ])->and($data['owed'])->toBe(money(1175000))->and($data['debts'][5]['contact_name'])->toStartWith('Al Noor');

    // January alone: the statement is 1,000 less 20, and asks for 80 more. 2% of the 900 that are left are 18.00; the 300 have none.
    DB::table('scheduled_items')->delete();
    DB::table('dues')->delete();
    $two = ($this->plan)('?extra=12000')['interest']['amount'];
    expect($two)->toBe(1560 + interestAfter(128000 - 8000 - 12000 + 1560, 12000, 12800));
});

/** From February on: the 10% that are asked for or `$least`, which is that of now, and the extra money. */
function interestAfter(int $left, int $extra, int $least): int
{
    for ($interest = 0; $left > 0; $interest += $cost, $left += $cost) {
        $left -= min($left, max((int) ceil($left / 10), $least) + $extra);
        $cost = (int) round($left * 0.02);
    }

    return $interest;
}

it('takes what is late now, and a card from its next day to pay on', function () {
    // The statement of December is paid, and 500 were bought since: the next day to pay is in February.
    $card = ($this->card)(0);
    onCard($this->workspace, $card, -50000, '2027-01-10');
    Carbon::setTestNow('2026-11-12 10:00:00');
    monthly($this->workspace, $this->bank, 'Late', 10000, '2026-11-20', 'installment', ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-11-20', 'total_occurrences' => 2]]);
    Carbon::setTestNow('2027-01-12 10:00:00');
    $data = ($this->plan)();
    // 50, and 100 that the instalments free: 350, 7.00. 207, 4.14. 61.14, 1.22... and nothing in May.
    expect(($this->ends)($data))->toBe(['Gold card' => '2027-05', 'Late' => '2027-01'])->and($data['interest'])->toBe(money(700 + 414 + 122));
});

it('says what never ends and what nobody agreed on', function () {
    ($this->card)(300000, ['min_payment_percent' => '2', 'monthly_interest_rate' => '3']);
    owed($this->workspace, 'payable', 5000, null, 'Lunch');
    $data = ($this->plan)('?method=snowball');
    expect($data)->toMatchArray(['ends_on' => null, 'interest' => null, 'interest_of_least' => null, 'kept' => null])
        ->and(array_column($data['debts'], 'problem', 'name'))->toBe(['Lunch' => 'no_payment', 'Gold card' => 'never_ends'])
        ->and($data = ($this->plan)('?extra=100000'))->toMatchArray(['interest_of_least' => null, 'kept' => null, 'ends_on' => '2027-03'])
        ->and($data['interest']['amount'])->toBeGreaterThan(0);

    // A card of which nobody has said what the bank takes.
    DB::table('card_statements')->delete();
    DB::table('credit_cards')->delete();
    $data = ($this->plan)();
    expect(array_column($data['debts'], 'problem', 'name'))->toBe(['Lunch' => 'no_payment', 'Gold card' => 'no_payment'])
        ->and([$data['debts'][1]['rate'], $data['interest'], $data['kept'], $data['first']['reason']])->toBe([null, money(0), money(0), 'smallest']);
});

it('is empty without debts, and refuses what it does not know', function () {
    expect(($this->plan)())->toEqual(['method' => 'avalanche', 'extra' => money(0), 'starts_on' => '2027-01', 'ends_on' => null, 'owed' => money(0), 'interest' => money(0), 'interest_of_least' => money(0),
        'kept' => money(0), 'first' => null, 'debts' => [], 'without_rate' => [], 'leaves_out' => []]);
    foreach (['?extra=-1' => 'extra', '?extra=1.5' => 'extra', '?extra=' => 'extra', '?extra=1000000000000000' => 'extra', '?method=random' => 'method', '?method[]=snowball' => 'method'] as $query => $field) {
        expect(($this->ask)($query)->assertUnprocessable()->assertContract()->json('error.details.fields'))->toHaveKey($field);
    }
});

it('counts at the rates of today, and names what has none', function () {
    Rates::feed('2027-01-12', ['EGP' => '50', 'KWD' => '0.3']);
    $dollars = Accounts::make($this->workspace, ['name' => 'Dollars', 'currency' => 'USD'], 100000);
    ($this->parts)('Course', 3333, 3, account: $dollars);
    $dirhams = Accounts::make($this->workspace, ['name' => 'Dirhams', 'currency' => 'AED'], 100000);
    $lost = ($this->parts)('Visa fees', 100, 2, account: $dirhams);
    ($this->card)(1000, ['min_payment_percent' => '100'], ['currency' => 'USD']);
    $data = ($this->plan)();
    expect(array_column($data['debts'], 'left', 'name'))->toBe(['Gold card' => money(50000), 'Course' => money(499950)])
        ->and($data['owed'])->toBe(money(549950))->and($data['ends_on'])->toBe('2027-03')
        ->and($data['without_rate'])->toBe([['record' => ['type' => 'scheduled_item', 'id' => $lost->id], 'name' => 'Visa fees', 'left' => money(200, 'AED')]]);
});

it('keeps the private debts of a member from everybody else', function () {
    $mona = Tenants::member($this->workspace);
    $safe = Accounts::make($this->workspace, ['name' => 'Hidden', 'visibility' => 'private'], 100000, $mona);
    ($this->parts)('Ring', 10000, 5, account: $safe, by: $mona);
    ($this->card)(80000, account: ['name' => 'Hidden card', 'visibility' => 'private'], as: $mona);
    ($this->parts)('Fridge', 30000, 3);
    expect(($this->names)(($this->plan)('', $mona)))->toBe(['Hidden card', 'Ring', 'Fridge']);

    $alone = ($this->plan)();
    expect(($this->names)($alone))->toBe(['Fridge'])->and($alone['owed'])->toBe(money(90000))->and(json_encode($alone))->not->toContain('Hidden')
        ->and($alone)->toMatchArray(['ends_on' => '2027-03', 'interest' => money(0), 'leaves_out' => []]);
});

it('shows a viewer the plan, and everybody only what they may see', function () {
    ($this->card)();
    ($this->parts)('Fridge', 30000, 3);
    owed($this->workspace, 'payable', 5000, '2027-02-01', 'Lunch');
    expect(($this->names)(($this->plan)('', Tenants::member($this->workspace, Role::VIEWER))))->toBe(['Gold card', 'Lunch', 'Fridge']);

    foreach ([['credit_cards', 'Gold card'], ['scheduled', 'Fridge'], ['dues', 'Lunch']] as [$part, $name]) {
        $data = ($this->plan)('', Tenants::member($this->workspace, Tenants::role($this->workspace, "Only {$part}", ['planning.view', "{$part}.view"])));
        expect(($this->names)($data))->toBe([$name])->and($data['leaves_out'])->toBe(array_values(array_diff(['credit_cards', 'scheduled', 'dues'], [$part])));
    }
    ($this->ask)('', Tenants::member($this->workspace, Tenants::role($this->workspace, 'No plan', ['credit_cards.view', 'scheduled.view', 'dues.view'])))->assertForbidden()->assertContract();

    Features::disable($this->workspace, 'credit_cards');
    expect(($this->names)($data = ($this->plan)()))->toBe(['Lunch', 'Fridge', 'Gold card'])->and([$data['debts'][2]['rate'], $data['leaves_out']])->toBe([null, []]);
    Features::disable($this->workspace, 'planning');
    ($this->ask)()->assertForbidden()->assertContract();
});

it('never reaches another workspace', function () {
    ($this->card)();
    ($this->parts)('Fridge', 30000, 3);
    owed($this->workspace, 'payable', 5000, '2027-02-01');
    $other = Tenants::workspace();
    Features::enable($other, 'planning', 'credit_cards');
    RestrictedDatabaseRole::assume();
    expect(($this->ask)('', $other->owner, $other)->assertOk()->json('data.debts'))->toBe([])
        ->and(($this->plan)()['debts'])->toHaveCount(3);
    ($this->ask)('', $other->owner)->assertForbidden();
});

it('has its place in the navigation for who may see it', function () {
    $nav = fn ($user) => collect(Tenants::as($this, $user, $this->workspace)->getJson('/api/v1/me/capabilities')->assertOk()->json('nav'))->firstWhere('key', 'debts');
    expect($nav($this->workspace->owner))->toBe(['key' => 'debts', 'route' => '/app/debts', 'icon' => 'flag'])
        ->and($nav(Tenants::member($this->workspace, Tenants::role($this->workspace, 'No plan', ['scheduled.view']))))->toBeNull();
});

it('answers quickly with 200 debts', function () {
    $loan = monthly($this->workspace, $this->bank, 'Loan', 0, '2027-01-20', 'loan', ['loan' => ['principal' => money(36000000), 'annual_rate' => '18.5', 'method' => 'reducing'], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-20', 'total_occurrences' => 360]]);
    $card = ($this->card)(3000000, ['min_payment_percent' => '5', 'monthly_interest_rate' => '4.9']);
    $copy = function (string $table, string $column, string $id, string $parent = '') {
        $rows = DB::table($table)->where($column, $id)->get()->map(fn (object $row): array => array_diff_key((array) $row, ['next_sort' => 1]))->all();
        foreach (range(1, 99) as $n) {
            $owner = sprintf('01jb%s%020d', substr($id, -2), $n);
            DB::table($table)->insert(array_map(fn (array $row, int $at): array => [...$row, 'id' => $column === 'id' ? $owner : sprintf('01jc%s%014d%06d', substr($id, -2), $n, $at), ...($column === 'id' ? [] : [$column => $owner])], $rows, array_keys($rows)));
        }
    };
    Tenants::within($this->workspace, function () use ($copy, $loan, $card) {
        $copy('scheduled_items', 'id', $loan->id);
        $copy('scheduled_occurrences', 'scheduled_item_id', $loan->id);
        $copy('accounts', 'id', $card->id);
        $copy('credit_cards', 'account_id', $card->id);
        $copy('card_statements', 'account_id', $card->id);
    });
    RestrictedDatabaseRole::assume();
    ($this->plan)();
    $started = microtime(true);
    $data = ($this->ask)('?extra=100000')->assertOk()->json('data');
    expect($data['debts'])->toHaveCount(200)->and(microtime(true) - $started)->toBeLessThan(3.0);
});

it('pays what saves with every pound before a loan with interest on the whole', function () {
    $loan = fn (string $title, int $principal, string $rate, string $method) => monthly($this->workspace, $this->bank, $title, 0, '2027-01-20', 'loan', [
        'loan' => ['principal' => money($principal), 'annual_rate' => $rate, 'method' => $method], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-20', 'total_occurrences' => 36],
    ]);
    // 11% on the whole costs 20.8% of what is owed meanwhile, but a pound more on it saves nothing until all of it can be paid.
    $loan('Flat', 10000000, '11', 'flat');
    $loan('Reducing', 8000000, '20', 'reducing');
    $plan = ($this->plan)('?extra=400000');
    expect(($this->names)($plan))->toBe(['Reducing', 'Flat'])->and($plan['interest']['amount'])->toBeLessThanOrEqual(($this->plan)('?extra=400000&method=snowball')['interest']['amount'])
        ->and($plan['first']['reason'])->toBe('most_expensive');
});

it('uses what a debt frees only from the month in which it would have been paid', function () {
    monthly($this->workspace, $this->bank, 'Sofa', 100000, '2027-07-20', 'installment', ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-07-20', 'total_occurrences' => 3]]);
    owed($this->workspace, 'payable', 2400000, null, 'Loan from Hany');
    // January: the sofa. Five months of 3,000, and 4,000 from July on: 9,000 are left then, and 1,000 in September.
    expect(($this->ends)(($this->plan)('?method=snowball&extra=300000')))->toBe(['Sofa' => '2027-01', 'Loan from Hany' => '2027-09']);
});

it('asks for the least of the statement only for that statement', function () {
    // 100 on the statement, at least 10 of it. 20,000 were bought since.
    $card = ($this->card)(10000);
    onCard($this->workspace, $card, -2000000, '2027-01-10');
    $plan = ($this->plan)();
    // 10% of all that is owed now, 2,010, each month from February on, and not 10. At 2% that takes twelve payments.
    expect($plan['debts'][0]['ends_on'])->toBe('2028-01');

    // The other way round: 10,000 on the statement, of which 9,500 are paid. Nothing more is asked for in January, and then 50 a month and not 1,000.
    Transactions::income($this->workspace, $card, 2010000, ['occurred_on' => '2027-01-12']);
    $blue = ($this->card)(1000000, account: ['name' => 'Blue card']);
    onCard($this->workspace, $blue, 950000, '2027-01-11');
    expect(($this->ends)(($this->plan)()))->toBe(['Blue card' => '2028-01']);
});

it('has the interest of a statement once, also when it is recorded', function () {
    $card = ($this->card)();
    Carbon::setTestNow('2027-01-28 10:00:00');
    $statement = Tenants::within($this->workspace, fn () => CardStatement::query()->where('account_id', $card->id)->firstOrFail());
    // January: 100, and 2% of 900. Then 20 of it are on the card, because the bank took them on 1,000.
    $before = ($this->plan)()['interest']['amount'];
    $interest = Tenants::within($this->workspace, fn () => app(RecordSuggestion::class)->handle($card, 'interest', $statement->id), as: $this->workspace->owner);
    $after = ($this->plan)();
    expect($after['owed'])->toBe(money(102000));
    // January: 100 and no interest. From February on 102 a month, a tenth of what is owed now.
    expect($after['interest']['amount'])->toBe(interestAfter(92000, 0, 10200));

    // Three days into February it is the interest of January. What is not paid now has that of February: 2% of 900.
    Carbon::setTestNow('2027-02-03 10:00:00');
    expect(($this->plan)()['interest']['amount'])->toBe(1800 + interestAfter(93800, 0, 10200));
    Carbon::setTestNow('2027-01-28 10:00:00');

    // Cancelled: the bank has not taken it yet.
    Tenants::as($this, $this->workspace->owner, $this->workspace)->postJson("/api/v1/transactions/{$interest->id}/void", ['reason' => 'x'])->assertOk();
    expect(($this->plan)()['interest']['amount'])->toBe($before);
});

it('counts a card that was archived with something on it', function () {
    $card = ($this->card)();
    $paid = ($this->card)(0, account: ['name' => 'Paid card']);
    $before = ($this->plan)();
    DB::table('accounts')->whereIn('id', [$card->id, $paid->id])->update(['is_archived' => true]);
    expect(($this->plan)())->toBe($before)->and($before['debts'])->toHaveCount(1);
});

it('says what is owed on cards while nobody uses the cards', function () {
    $mona = Tenants::member($this->workspace);
    $card = ($this->card)();
    ($this->card)(7000, account: ['name' => 'Hidden card', 'visibility' => 'private'], as: $mona);
    Features::disable($this->workspace, 'credit_cards');
    $plan = ($this->plan)('?extra=40000');
    expect($plan['debts'])->toBe([['record' => ['type' => 'credit_card', 'id' => $card->id], 'kind' => 'card', 'name' => 'Gold card', 'contact_name' => null, 'left' => money(100000), 'rate' => null, 'ends_on' => '2027-03', 'problem' => null]])
        ->and([$plan['interest'], $plan['leaves_out']])->toBe([money(0), []])
        ->and(($this->names)(($this->plan)('', $mona)))->toBe(['Hidden card', 'Gold card']);
    // As the balance of the account: for who sees accounts.
    $plan = ($this->plan)('', Tenants::member($this->workspace, Tenants::role($this->workspace, 'No accounts', ['planning.view', 'credit_cards.view', 'scheduled.view', 'dues.view'])));
    expect([$plan['debts'], $plan['leaves_out']])->toBe([[], ['credit_cards']]);
});

it('follows what is recorded', function () {
    $card = ($this->card)();
    Transactions::income($this->workspace, $card, 100000, ['occurred_on' => '2027-01-12']);
    expect(($this->plan)()['debts'])->toBe([]);
});
