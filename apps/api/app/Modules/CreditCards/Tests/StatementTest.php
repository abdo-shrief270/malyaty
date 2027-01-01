<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CreditCards\Events\CardPaymentDue;
use App\Modules\CreditCards\Events\CardStatementClosed;
use App\Modules\CreditCards\Jobs\CloseCardStatements;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Support\CardDays;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-01-10 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    Features::enable($this->workspace, 'credit_cards');
    $this->bank = Accounts::make($this->workspace, ['type' => 'bank'], 100000000);
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace)->withHeader('Idempotency-Key', uniqid());
    $this->all = fn ($card): array => ($this->client)()->getJson("/api/v1/accounts/{$card->id}/statements?limit=100")->assertOk()->assertContract()->json('data');
    $this->shown = fn ($card): array => array_map(fn (array $one) => [$one['period_end_on'], $one['balance']['amount'], $one['paid']['amount'], $one['status'], $one['paid_on']], ($this->all)($card));
    $this->day = function (string $day): void {
        Carbon::setTestNow("{$day} 10:00:00");
        closeCards($this->workspace);
    };
    $this->void = fn (Transaction $entry) => ($this->client)()->postJson("/api/v1/transactions/{$entry->id}/void", ['reason' => 'x'])->assertOk();
});

it('has the right day in every month', function (int $number, array $ends) {
    $day = '2027-12-31';
    foreach ($ends as $end) {
        expect($day = CardDays::firstAfter($day, $number))->toBe($end)->and(CardDays::lastUpTo($end, $number))->toBe($end)->and(CardDays::lastUpTo(CardDays::plus($end, 1), $number))->toBe($end);
    }
})->with([
    [31, ['2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30', '2028-05-31']],
    [30, ['2028-01-30', '2028-02-29', '2028-03-30', '2028-04-30']],
    [29, ['2028-01-29', '2028-02-29', '2028-03-29']],
    [1, ['2028-01-01', '2028-02-01', '2028-03-01']],
]);

it('closes over February and the change to summer time, each once', function () {
    // Clocks in Egypt go forward on the last Friday of April, which skips midnight.
    Carbon::setTestNow('2027-01-31 10:00:00');
    $card = cardOf($this->workspace, ['statement_day' => 30, 'due_day' => 15], account: ['opening_on' => '2026-12-01']);
    foreach (['2027-02-28', '2027-02-28', '2027-03-01', '2027-03-30', '2027-04-29', '2027-04-30', '2027-05-01'] as $day) {
        ($this->day)($day);
    }
    expect(statementDays($this->workspace, $card))->toBe([
        ['2026-12-31', '2027-01-30', '2027-02-15'], ['2027-01-31', '2027-02-28', '2027-03-15'], ['2027-03-01', '2027-03-30', '2027-04-15'], ['2027-03-31', '2027-04-30', '2027-05-15'],
    ]);
});

it('queues the job in the morning of each workspace, and only where there are cards', function () {
    cardOf($this->workspace);
    $tokyo = Tenants::workspace(attributes: ['timezone' => 'Asia/Tokyo']);
    Accounts::make($tokyo, ['type' => 'credit_card']);
    cardOf($tokyo);
    Tenants::workspace(attributes: ['timezone' => 'Africa/Cairo']);
    Queue::fake();
    // In Cairo it is two hours later in winter and three in summer.
    foreach (['2027-04-29 03:00' => 1, '2027-04-29 02:00' => 0, '2027-04-30 02:00' => 1, '2027-04-30 03:00' => 0, '2027-04-30 20:00' => 1] as $now => $jobs) {
        Queue::fake();
        Carbon::setTestNow("{$now}:00");
        $this->artisan('cards:close')->assertSuccessful();
        Queue::assertPushed(CloseCardStatements::class, $jobs);
    }
    Queue::fake();
    $this->artisan('cards:close', ['--all' => true])->assertSuccessful();
    Queue::assertPushed(CloseCardStatements::class, 2);
});

it('catches up on days that were missed, and tells of none that is over', function () {
    Event::fake([CardStatementClosed::class, CardPaymentDue::class]);
    $card = cardOf($this->workspace, owes: 1000);
    Event::assertNotDispatched(CardStatementClosed::class);
    ($this->day)('2026-05-07');
    ($this->day)('2026-05-07');
    expect(array_column(statementDays($this->workspace, $card), 1))->toBe(['2026-01-05', '2026-02-05', '2026-03-05', '2026-04-05', '2026-05-05']);
    Event::assertDispatchedTimes(CardStatementClosed::class, 1);
    Event::assertNotDispatched(CardPaymentDue::class);

    ($this->day)('2026-05-21');
    Event::assertNotDispatched(CardPaymentDue::class);
    ($this->day)('2026-05-23');
    ($this->day)('2026-05-24');
    Event::assertDispatchedTimes(CardPaymentDue::class, 1);
    $last = Tenants::within($this->workspace, fn () => CardStatement::query()->where('period_end_on', '2026-05-05')->sole());
    Event::assertDispatched(CardPaymentDue::class, fn (CardPaymentDue $event) => $event->statementId === $last->id && $event->workspaceId === $this->workspace->id);

    Features::disable($this->workspace, 'credit_cards');
    ($this->day)('2026-06-07');
    expect(statementDays($this->workspace, $card))->toHaveCount(5);
});

it('says nothing of a payment that is made already', function () {
    Event::fake([CardPaymentDue::class]);
    $card = cardOf($this->workspace, owes: 1000);
    onCard($this->workspace, $card, 1000, '2026-01-10');
    ($this->day)('2026-01-24');
    Event::assertNotDispatched(CardPaymentDue::class);
});

it('begins with the first statement day after the account was opened', function () {
    $card = cardOf($this->workspace, account: ['opening_on' => '2026-01-06'], owes: 100);
    expect(statementDays($this->workspace, $card))->toBe([]);
    ($this->client)()->getJson("/api/v1/accounts/{$card->id}/card")->assertOk()->assertJsonPath('data.open_period.from', '2026-01-06')->assertJsonPath('data.open_period.closes_on', '2026-02-05');
    ($this->day)('2026-02-05');
    expect(statementDays($this->workspace, $card))->toBe([['2026-01-06', '2026-02-05', '2026-02-25']]);
});

it('pays the oldest statement first', function () {
    $card = cardOf($this->workspace, owes: 10000);
    onCard($this->workspace, $card, -5000, '2026-01-10');
    ($this->day)('2026-02-05');
    expect(($this->shown)($card))->toBe([['2026-02-05', 15000, 0, 'open', null], ['2026-01-05', 10000, 0, 'overdue', null]])
        ->and(($this->client)()->getJson('/api/v1/cards')->json('data.0.overdue'))->toBe(money(10000))
        ->and(($this->client)()->getJson('/api/v1/cards')->json('data.0.to_pay.amount'))->toBe(money(15000));

    // A day after the statement, and never on it.
    Carbon::setTestNow('2026-02-08 10:00:00');
    Transactions::transfer($this->workspace, $this->bank, $card, 4000, ['occurred_on' => '2026-02-06']);
    onCard($this->workspace, $card, 6000, '2026-02-07');
    expect(($this->shown)($card))->toBe([['2026-02-05', 15000, 10000, 'partial', null], ['2026-01-05', 10000, 10000, 'paid', '2026-02-07']]);
    onCard($this->workspace, $card, 9000, '2026-02-08');
    expect(($this->shown)($card))->toBe([['2026-02-05', 15000, 15000, 'paid', '2026-02-08'], ['2026-01-05', 10000, 10000, 'paid', '2026-02-07']])
        ->and(($this->client)()->getJson('/api/v1/cards')->json('data.0'))->toMatchArray(['to_pay' => null, 'overdue' => null, 'used' => money(0)]);
});

it('follows what is recorded late until it is paid, and not after', function () {
    $card = cardOf($this->workspace, owes: 10000);
    $late = onCard($this->workspace, $card, -700, '2026-01-04');
    expect(($this->shown)($card))->toBe([['2026-01-05', 10700, 0, 'open', null]]);
    ($this->void)($late);
    $payment = onCard($this->workspace, $card, 10000, '2026-01-09');
    expect(($this->shown)($card))->toBe([['2026-01-05', 10000, 10000, 'paid', '2026-01-09']]);

    // Too late for this one: it is in the next one.
    onCard($this->workspace, $card, -300, '2026-01-03');
    expect(($this->shown)($card))->toBe([['2026-01-05', 10000, 10000, 'paid', '2026-01-09']]);
    ($this->day)('2026-02-05');
    expect(($this->shown)($card)[0])->toBe(['2026-02-05', 300, 0, 'open', null]);

    // The payment bounced: now it is what the transactions say.
    ($this->void)($payment);
    expect(($this->shown)($card))->toBe([['2026-02-05', 10300, 0, 'open', null], ['2026-01-05', 10300, 0, 'overdue', null]]);
    onCard($this->workspace, $card, 10000, '2026-02-05');
    expect(($this->shown)($card)[1])->toBe(['2026-01-05', 10300, 10000, 'partial', null]);
});

it('shows again what an older payment had paid when that is taken back', function (int $second) {
    $card = cardOf($this->workspace, owes: 10000);
    $first = onCard($this->workspace, $card, 10000, '2026-01-10');
    onCard($this->workspace, $card, -$second, '2026-01-10');
    ($this->day)('2026-02-05');
    Carbon::setTestNow('2026-02-06 10:00:00');
    onCard($this->workspace, $card, $second, '2026-02-06');
    expect(array_column(($this->shown)($card), 3))->toBe(['paid', 'paid']);

    ($this->void)($first);
    // The second payment pays the older statement first.
    $ofFirst = min($second, 10000);
    expect(($this->shown)($card))->toBe([
        ['2026-02-05', 10000 + $second, $second, 'partial', null],
        ['2026-01-05', 10000, $ofFirst, $ofFirst < 10000 ? 'partial' : 'paid', $ofFirst < 10000 ? null : '2026-02-06'],
    ])->and(($this->client)()->getJson('/api/v1/cards')->json('data.0'))->toMatchArray(['used' => money(10000)])
        ->and(($this->client)()->getJson('/api/v1/cards')->json('data.0.to_pay.amount'))->toBe(money(10000));
})->with([5000, 15000]);

it('owes nothing when more was paid', function () {
    $card = cardOf($this->workspace);
    onCard($this->workspace, $card, 500, '2026-01-02');
    expect(($this->shown)($card))->toBe([['2026-01-05', -500, 0, 'paid', null]]);
    // Not over yet: its day to pay is still to come.
    onCard($this->workspace, $card, -800, '2026-01-02');
    expect(($this->shown)($card))->toBe([['2026-01-05', 300, 0, 'open', null]]);
});

it('says the same as a slow recount, whatever is bought, paid, taken back or recorded late', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    $card = cardOf($this->workspace, ['statement_day' => $pick([1, 15, 31]), 'due_day' => $pick([10, 28, 31]), 'min_payment_percent' => $pick(['5', '7.25', '100'])], owes: $random->getInt(0, 50000));
    $day = Carbon::parse('2026-01-10');
    $entries = $remembered = [];
    for ($step = 0; $step < 60; $step++) {
        $on = fn (int $back): string => max($day->copy()->subDays($random->getInt(0, $back))->toDateString(), '2026-01-01');
        match ($random->getInt(0, 9)) {
            0, 1, 2 => ($this->day)($day->addDays($random->getInt(1, 20))->toDateString()),
            3, 4 => $entries[] = onCard($this->workspace, $card, -$random->getInt(1, 20000), $on(3)),
            5 => $entries[] = onCard($this->workspace, $card, -$random->getInt(1, 20000), $on(60)),
            6 => $entries[] = Transactions::transfer($this->workspace, $this->bank, $card, $random->getInt(1, 60000), ['occurred_on' => $on(5)])[1],
            7 => $entries[] = onCard($this->workspace, $card, $random->getInt(1, 5000), $on(40)),
            8 => $entries === [] ? null : ($this->client)()->postJson('/api/v1/transactions/'.$pick($entries)->id.'/void', ['reason' => 'x']),
            9 => $entries === [] ? null : ($this->client)()->patchJson('/api/v1/transactions/'.$pick($entries)->id, $pick([['occurred_on' => $on(50)], ['amount' => money($random->getInt(1, 30000))]])),
        };
        $expected = array_map(fn (string $end, array $one): array => [$end, ...$one], array_keys($slow = recountStatements($this->workspace, $card, $day->toDateString(), $remembered)), $slow);
        $fast = array_map(fn (array $one) => [$one['period_end_on'], $one['balance']['amount'], $one['minimum']['amount'], $one['paid']['amount'], $one['status'], $one['balance']['amount'] > 0 ? $one['paid_on'] : null], array_reverse(($this->all)($card)));
        expect($fast)->toBe($expected);
        $shown = ($this->client)()->getJson("/api/v1/accounts/{$card->id}/card")->assertOk()->assertContract()->json('data');
        $last = array_last($expected);
        expect($shown['used']['amount'])->toBe(max(-balanceOf($card), 0))->and($shown['to_pay']['amount']['amount'] ?? 0)->toBe($last === null ? 0 : max($last[1], 0) - $last[3]);
    }
    ksort($remembered);
    expect(Tenants::within($this->workspace, fn () => CardStatement::query()->whereNotNull('settled_balance_amount')->orderBy('period_end_on')->pluck('settled_balance_amount', 'period_end_on')->all()))->toBe(array_map(fn (array $one): int => $one[0], $remembered));
    Transactions::assertBalanced($this->workspace);
})->with([1, 2, 3, 4, 5, 6]);

it('suggests what the bank adds, once', function () {
    $card = cardOf($this->workspace, ['late_fee' => money(10000), 'monthly_interest_rate' => '3.5', 'annual_fee' => money(30000), 'annual_fee_month' => 2], owes: 200001);
    $path = "/api/v1/accounts/{$card->id}/card/suggestions";
    $kinds = fn (): array => array_map(fn (array $one) => [$one['kind'], $one['amount']['amount']], ($this->client)()->getJson($path)->assertOk()->assertContract()->json('data'));
    $record = fn (array $body) => ($this->client)()->postJson($path, $body)->assertContract();
    ($this->day)('2026-01-25');
    expect($kinds())->toBe([]);
    $statement = ($this->all)($card)[0]['id'];
    $record(['kind' => 'late_fee', 'statement_id' => $statement])->assertApiError(409, 'suggestion_gone');

    ($this->day)('2026-01-26');
    // What is paid now was not paid in time.
    onCard($this->workspace, $card, 1000, '2026-01-25');
    onCard($this->workspace, $card, 100000, '2026-01-26');
    // 3.5% of 1,990.01
    expect($kinds())->toBe([['late_fee', 10000], ['interest', 6965]]);
    $record(['kind' => 'late_fee'])->assertValidationFailed(['statement_id']);
    $record(['kind' => 'interest', 'statement_id' => $statement, 'amount' => money(5, 'USD')])->assertValidationFailed(['amount']);
    $record(['kind' => 'interest', 'statement_id' => $statement, 'occurred_on' => '2026-01-27'])->assertValidationFailed(['occurred_on']);
    $fee = $record(['kind' => 'late_fee', 'statement_id' => strtoupper($statement)])->assertCreated()->assertJsonPath('data.status', 'posted')->json('data.transaction_id');
    $record(['kind' => 'interest', 'statement_id' => $statement, 'amount' => money(7000), 'occurred_on' => '2026-01-26'])->assertCreated();
    $record(['kind' => 'late_fee', 'statement_id' => $statement])->assertApiError(409, 'suggestion_gone');
    expect($kinds())->toBe([])->and(balanceOf($card))->toBe(-200001 + 101000 - 17000)
        ->and(Tenants::within($this->workspace, fn () => Transaction::query()->findOrFail($fee)->lines->first()->category->system_key))->toBe('card_late_fee');

    ($this->void)(stored($this->workspace, $fee));
    expect($kinds())->toBe([['late_fee', 10000]]);

    ($this->day)('2026-02-01');
    expect($kinds())->toBe([['late_fee', 10000], ['annual_fee', 30000]]);
    $record(['kind' => 'annual_fee'])->assertCreated();
    expect($kinds())->toBe([['late_fee', 10000]]);
    Carbon::setTestNow('2027-02-01 10:00:00');
    expect(array_column($kinds(), 0))->toContain('annual_fee');
});

it('charges no late fee when the least was paid in time', function () {
    $card = cardOf($this->workspace, ['late_fee' => money(10000), 'monthly_interest_rate' => '1'], owes: 100000);
    onCard($this->workspace, $card, 5000, '2026-01-10');
    Carbon::setTestNow('2026-01-26 10:00:00');
    expect(array_column(($this->client)()->getJson("/api/v1/accounts/{$card->id}/card/suggestions")->json('data'), 'amount', 'kind'))->toBe(['interest' => money(950)])
        ->and(($this->shown)($card)[0][3])->toBe('partial');
});

it('works with amounts of no and of three decimals', function (string $currency, int $owes, int $minimum) {
    $card = cardOf($this->workspace, ['min_payment_percent' => '5'], $owes, ['currency' => $currency]);
    expect(($this->all)($card)[0]['minimum'])->toBe(money($minimum, $currency));
})->with([['JPY', 10001, 501], ['KWD', 123456, 6173], ['USD', 1, 1]]);

it('keeps a private card from everybody else', function () {
    Event::fake([CardStatementClosed::class]);
    $member = Tenants::member($this->workspace);
    $manager = Tenants::member($this->workspace, 'admin');
    $mine = cardOf($this->workspace, ['late_fee' => money(100), 'annual_fee' => money(100), 'annual_fee_month' => 1], 90000, ['visibility' => 'private', 'name' => 'Secret card'], $member);
    $path = "/api/v1/accounts/{$mine->id}";
    Carbon::setTestNow('2026-01-27 10:00:00');
    $statement = ($this->client)($member)->getJson("{$path}/statements")->assertOk()->json('data.0.id');
    ($this->client)($member)->postJson("{$path}/rewards", ['kind' => 'points', 'value' => 77, 'note' => 'Secret'])->assertCreated();
    foreach (['late_fee', 'annual_fee'] as $kind) {
        ($this->client)($member)->postJson("{$path}/card/suggestions", ['kind' => $kind, 'statement_id' => $kind === 'late_fee' ? $statement : null])->assertCreated();
    }
    ($this->client)($member)->putJson("{$path}/card", cardTerms())->assertOk();

    foreach ([$this->owner, $manager] as $other) {
        foreach (['card', 'statements', 'card/suggestions', 'rewards'] as $read) {
            ($this->client)($other)->getJson("{$path}/{$read}")->assertNotFound();
        }
        ($this->client)($other)->putJson("{$path}/card", cardTerms())->assertNotFound();
        ($this->client)($other)->postJson("{$path}/rewards", ['kind' => 'points', 'value' => 1])->assertNotFound();
        ($this->client)($other)->postJson("{$path}/card/suggestions", ['kind' => 'annual_fee'])->assertNotFound();
        expect(($this->client)($other)->getJson('/api/v1/cards')->json('data'))->toBe([])
            ->and(($this->client)($other)->getJson('/api/v1/dashboard?keys=card_due')->json('widgets.0.data'))->toBe(['cards' => [], 'count' => 0]);
        // The first use of the categories too: nothing says who it was.
        $log = ($this->client)($other)->getJson('/api/v1/activity?limit=100')->assertOk()->json('data');
        expect(array_filter(['Secret', $member->name, $member->id, $mine->id, $statement], fn (string $word) => str_contains(json_encode($log), $word)))->toBe([]);
    }
    // The job closes it too, and says so with ids.
    ($this->day)('2026-02-05');
    expect(statementDays($this->workspace, $mine))->toHaveCount(2);
    Event::assertDispatched(CardStatementClosed::class, fn (CardStatementClosed $event) => array_keys((array) $event) === ['workspaceId', 'statementId']);

    // Shared from now on, its card is for everybody. Hidden again, it is not.
    ($this->client)($member)->patchJson($path, ['visibility' => 'workspace'])->assertOk();
    ($this->client)()->getJson("{$path}/card")->assertOk();
    ($this->client)($member)->patchJson($path, ['visibility' => 'private'])->assertOk();
    ($this->client)()->getJson("{$path}/card")->assertNotFound();
});
