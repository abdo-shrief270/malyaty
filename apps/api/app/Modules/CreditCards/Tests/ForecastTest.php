<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CreditCards\Support\CardDays;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Forecast/Tests/Helpers.php';

// The card of the screens: the statement of December came to 6,900, and since then 1,500 were bought. The fridge has nine payments left.
beforeEach(function () {
    Carbon::setTestNow('2027-01-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'forecast', 'credit_cards');
    $this->bank = Accounts::make($this->workspace, ['type' => 'bank', 'name' => 'Bank'], 4625000);
    $this->card = cardOf($this->workspace, ['statement_day' => 31, 'due_day' => 25], 690000, ['name' => 'Nile Bank card']);
    closeCards($this->workspace);
    onCard($this->workspace, $this->card, -150000, '2027-01-07');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->safe = fn ($user = null): array => ($this->client)($user)->getJson('/api/v1/safe-to-spend')->assertOk()->assertContract()->json('data');
    $this->groups = fn (array $data): array => array_column(array_map(fn (array $group) => [$group['group'], $group['amount']['amount']], $data['groups']), 1, 0);
    /** What is to pay for cards within a year: the day, the amount, whether it is an estimate and the day it was meant for. */
    $this->ahead = fn ($user = null): array => Tenants::within($this->workspace, fn () => array_map(
        fn (Movement $one) => [$one->on(now()->toDateString()), -$one->amount->amount, $one->isEstimate, $one->plannedOn],
        array_values(array_filter(app(Ahead::class)->until(app(Ahead::class)->dayIn(12))->movements, fn (Movement $one) => $one->group === Movement::CARD)),
    ), as: $user ?? $this->workspace->owner);
    $this->fridge = fn () => monthly($this->workspace, $this->card, 'Fridge', 200000, '2027-01-20', 'card_installment', ['paid_before' => 3, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-20', 'total_occurrences' => 9]]);
});

it('answers the numbers of the screen with a real card and a real gameya', function () {
    monthly($this->workspace, $this->bank, 'Electricity and internet', 135000, '2027-01-15');
    monthly($this->workspace, $this->bank, 'Rent', 900000, '2027-01-20');
    monthly($this->workspace, $this->bank, "Gam'eya", 200000, '2027-01-26', 'gameya', ['turn' => 5, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-26', 'total_occurrences' => 10]]);
    monthly($this->workspace, $this->bank, 'Salary', 2200000, '2027-01-28', 'salary');
    ($this->fridge)();

    // 46,250 - 10,350 - 6,900 - 2,000 = 27,000
    $data = ($this->safe)();
    expect($data)->toMatchArray([
        'amount' => money(2700000), 'in_accounts' => money(4625000), 'goes_out' => money(1925000),
        'groups' => [
            ['group' => 'bills', 'amount' => money(1035000), 'count' => 2],
            ['group' => 'card', 'amount' => money(690000), 'count' => 1],
            ['group' => 'gameya', 'amount' => money(200000), 'count' => 1],
        ],
        'until' => ['on' => '2027-01-28', 'reason' => 'income', 'title' => 'Salary'], 'days' => 16,
    ]);
    // The instalment is shown on its day. It is paid with the card: in February, with what was bought since.
    expect(array_map(fn (array $one) => [$one['title'], $one['amount']['amount'], $one['counts']], $data['coming_up']))->toBe([
        ['Electricity and internet', 135000, true], ['Rent', 900000, true], ['Fridge', 200000, false], ['Nile Bank card', 690000, true], ["Gam'eya", 200000, true],
    ])->and($data['coming_up'][3])->toMatchArray(['on' => '2027-01-25', 'group' => 'card', 'kind' => 'card_statement', 'record' => ['type' => 'credit_card', 'id' => $this->card->id], 'account_id' => null, 'is_estimate' => false])
        ->and(array_slice(($this->ahead)(), 0, 3))->toBe([['2027-01-25', 690000, false, '2027-01-25'], ['2027-02-25', 350000, true, '2027-02-25'], ['2027-03-25', 200000, true, '2027-03-25']])
        // All of it in a year: what is owed, and nine payments.
        ->and(array_sum(array_column(($this->ahead)(), 1)))->toBe(840000 + 9 * 200000);
});

it('has the least of each statement when the workspace wants that, and the rest in the next one', function () {
    ($this->client)()->putJson('/api/v1/forecast/settings', ['card_payment' => 'minimum', 'with_goals' => false])->assertOk();
    // 5% of 6,900. Then of 6,555 and 1,500 together: 402.75. Then of 7,652.25, rounded up.
    expect(array_slice(($this->ahead)(), 0, 3))->toBe([['2027-01-25', 34500, false, '2027-01-25'], ['2027-02-25', 40275, true, '2027-02-25'], ['2027-03-25', 38262, true, '2027-03-25']]);
    onCard($this->workspace, $this->card, 20000, '2027-01-10');
    expect(($this->ahead)()[0][1])->toBe(14500);
    onCard($this->workspace, $this->card, 20000, '2027-01-11');
    expect(($this->ahead)()[0])->toBe(['2027-02-25', 40000, true, '2027-02-25']);
});

it('is due today when it is late', function () {
    Carbon::setTestNow('2027-01-29 10:00:00');
    expect(array_slice(($this->ahead)(), 0, 2))->toBe([['2027-01-29', 690000, false, '2027-01-25'], ['2027-02-25', 150000, true, '2027-02-25']])
        ->and(($this->groups)(($this->safe)()))->toBe(['card' => 690000]);
});

it('counts a payment that waits once, and a paid one not at all', function () {
    $transfer = fn (int $amount, array $data) => Transactions::transfer($this->workspace, $this->bank, $this->card, $amount, $data);
    $transfer(250000, ['status' => 'pending', 'occurred_on' => '2027-01-20']);
    expect(($this->groups)(($this->safe)()))->toBe(['card' => 440000, 'waiting' => 250000]);
    // What is left over from the statement is for the next one, and it is the payment that counts on its own day.
    $transfer(500000, ['status' => 'pending', 'occurred_on' => '2027-01-22']);
    expect(($this->groups)(($this->safe)()))->toBe(['waiting' => 750000])->and(($this->ahead)())->toBe([['2027-02-25', 90000, true, '2027-02-25']]);

    Tenants::within($this->workspace, fn () => DB::table('transactions')->where('status', 'pending')->delete());
    $transfer(690000, ['occurred_on' => '2027-01-12']);
    expect(($this->safe)())->toMatchArray(['amount' => money(4625000 - 690000), 'groups' => []])->and(($this->ahead)())->toBe([['2027-02-25', 150000, true, '2027-02-25']]);
});

it('says nothing of a card that nobody gave its days, is archived, or is switched off', function () {
    Accounts::make($this->workspace, ['type' => 'credit_card'], -70000);
    Tenants::within($this->workspace, fn () => $this->card->forceFill(['is_archived' => true])->save());
    expect(($this->ahead)())->toBe([]);
    Tenants::within($this->workspace, fn () => $this->card->forceFill(['is_archived' => false])->save());
    expect(($this->ahead)())->toHaveCount(2);
    $role = Tenants::role($this->workspace, 'No cards', ['forecast.view', 'accounts.view', 'transactions.view']);
    expect(($this->safe)(Tenants::member($this->workspace, $role))['groups'])->toBe([]);
    Features::disable($this->workspace, 'credit_cards');
    expect(($this->safe)()['groups'])->toBe([]);
});

it('tells nobody of a private card, and nobody of a private account that pays', function () {
    $member = Tenants::member($this->workspace);
    $hidden = cardOf($this->workspace, ['statement_day' => 31, 'due_day' => 20], 1234567, ['name' => 'Hidden card', 'visibility' => 'private'], $member);
    closeCards($this->workspace);
    $safe = Accounts::make($this->workspace, ['visibility' => 'private'], 9000000, $member);
    foreach (['safe-to-spend', 'forecast', 'calendar?from=2027-01-01&to=2027-02-28', 'dashboard'] as $path) {
        expect(($this->client)()->getJson("/api/v1/{$path}")->assertOk()->getContent())->not->toContain('1234567')->not->toContain('Hidden card')->not->toContain($hidden->id);
    }
    expect(($this->groups)(($this->safe)()))->toBe(['card' => 690000])->and(($this->groups)(($this->safe)($member)))->toBe(['card' => 690000 + 1234567]);
    // Paid by the member from what only they see: for the others less is left to pay, and nothing else.
    Transactions::transfer($this->workspace, $safe, $this->card, 200000, ['status' => 'pending', 'occurred_on' => '2027-01-20'], $member);
    expect(($this->safe)())->toMatchArray(['in_accounts' => money(4625000), 'groups' => [['group' => 'card', 'amount' => money(490000), 'count' => 1]]])
        ->and(($this->groups)(($this->safe)($member)))->toBe(['card' => 490000 + 1234567, 'waiting' => 200000]);
});

it('keeps the event of a statement in a feed when it is closed', function () {
    Features::enable($this->workspace, 'calendar');
    $url = ($this->client)()->postJson('/api/v1/calendar-feeds', ['name' => 'Phone', 'shows_amounts' => true])->assertCreated()->json('meta.url');
    $ids = fn (): array => preg_match_all('/^UID:(credit_card-\S+-2027-02)/m', str_replace("\r\n ", '', $this->get($url)->assertOk()->getContent()), $found) ? $found[1] : [];
    $before = $ids();
    Carbon::setTestNow('2027-02-01 10:00:00');
    closeCards($this->workspace);
    expect($before)->toHaveCount(1)->and($ids())->toBe($before);
});

// Paid in full, all that was paid up to a statement is the most the card ever owed until its day, whatever its limits and days are.
it('pays exactly what is owed, whatever happened on the card', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $card = cardOf($this->workspace, ['statement_day' => $random->getInt(1, 31), 'due_day' => $random->getInt(1, 31)], $random->getInt(0, 200000), ['name' => 'Other', 'opening_on' => '2026-10-01']);
    Tenants::within($this->workspace, fn () => $this->card->forceFill(['is_archived' => true])->save());
    $day = fn (string $from, string $to) => date('Y-m-d', $random->getInt(strtotime($from), strtotime($to)));
    for ($n = 0; $n < 12; $n++) {
        onCard($this->workspace, $card, $random->getInt(0, 2) === 0 ? $random->getInt(1, 60000) : -$random->getInt(1, 40000), $day('2026-10-02', '2027-01-12'));
    }
    closeCards($this->workspace);
    for ($n = 0; $n < 6; $n++) {
        $data = ['status' => 'pending', 'occurred_on' => $day('2027-01-12', '2027-06-30')];
        $random->getInt(0, 1) === 0 ? Transactions::expense($this->workspace, $card, $random->getInt(1, 40000), $data) : Transactions::transfer($this->workspace, $this->bank, $card, $random->getInt(1, 60000), $data);
    }
    monthly($this->workspace, $card, 'Films', $random->getInt(1, 900), $day('2027-01-13', '2027-03-01'), 'subscription');

    $moves = Tenants::within($this->workspace, fn () => [
        'owed' => -(int) DB::table('accounts')->where('id', $card->id)->value('current_balance_amount'),
        'paid' => (int) DB::table('transactions')->where('account_id', $card->id)->where('status', 'pending')->where('direction', 'in')->sum('amount'),
        'last' => DB::table('card_statements')->where('account_id', $card->id)->max('period_end_on'),
        'bought' => [
            ...DB::table('transactions')->where('account_id', $card->id)->where('status', 'pending')->where('direction', 'out')->get(['occurred_on as day', 'amount'])->all(),
            ...DB::table('scheduled_occurrences')->where('status', 'open')->whereNull('transaction_id')->whereIn('scheduled_item_id', DB::table('scheduled_items')->where('account_id', $card->id)->select('id'))->get(['due_on as day', 'amount'])->all(),
        ],
        'terms' => DB::table('credit_cards')->where('account_id', $card->id)->first(['statement_day', 'due_day']),
    ]);
    $paid = $wanted = [];
    $most = 0;
    for ($end = $moves['last']; ($due = CardDays::firstAfter($end, $moves['terms']->due_day)) <= '2028-01-12'; $end = CardDays::firstAfter($end, $moves['terms']->statement_day)) {
        if ($end === $moves['last']) {
            // The one that is closed: at the end of its day.
            $then = Tenants::within($this->workspace, fn () => (int) DB::table('transactions')->where('account_id', $card->id)->where('status', 'posted')->where('occurred_on', '>', $end)->where('direction', 'out')->sum('amount'));
            $owed = $moves['owed'] - $then;
        } else {
            $owed = $moves['owed'] + array_sum(array_map(fn (object $one) => $one->day <= $end ? $one->amount : 0, $moves['bought']));
        }
        $most = max($most, $owed - $moves['paid']);
        $wanted[$due] = $most;
    }
    $movements = ($this->ahead)();
    foreach ($wanted as $due => $sum) {
        $paid[$due] = array_sum(array_map(fn (array $one) => $one[3] <= $due ? $one[1] : 0, $movements));
    }
    expect($paid)->toBe($wanted);
})->with(range(1, 15));
