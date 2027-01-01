<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CreditCards\Events\CardPaymentDue;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-01-10 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    Features::enable($this->workspace, 'credit_cards');
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace)->withHeader('Idempotency-Key', uniqid());
    $this->card = fn ($account, $user = null): array => ($this->client)($user)->getJson("/api/v1/accounts/{$account->id}/card")->assertOk()->assertContract()->json('data');
});

it('shows a card as the screen does', function () {
    $card = cardOf($this->workspace, ['reward_type' => 'cashback', 'reward_rate' => '1.5'], account: ['opening_on' => '2025-11-01', 'institution' => 'CIB', 'last_four' => '4242'], owes: 700000);
    $bank = Accounts::make($this->workspace, ['type' => 'bank'], 10000000);
    // Since the last statement: 870.00, 330.00 and 300.00.
    foreach ([87000, 33000, 30000] as $amount) {
        Transactions::expense($this->workspace, $card, $amount, ['occurred_on' => '2026-01-08']);
    }
    Transactions::transfer($this->workspace, $bank, $card, 10000, ['occurred_on' => '2026-01-07']);
    // A fridge of 24,000.00 over twelve months, of which three are paid.
    ($this->client)()->postJson('/api/v1/scheduled-items', ['kind' => 'card_installment', 'title' => 'Fridge', 'account_id' => $card->id, 'amount' => money(200000), 'paid_before' => 3,
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-02-01', 'total_occurrences' => 9]])->assertCreated();

    $shown = ($this->card)($card);
    expect($shown)->toMatchArray([
        'account' => ['id' => $card->id, 'name' => 'Visa', 'institution' => 'CIB', 'last_four' => '4242', 'currency' => 'EGP', 'visibility' => 'workspace', 'is_archived' => false],
        'used' => money(840000), 'kept' => money(1800000), 'available' => money(2360000), 'overdue' => null,
        'open_period' => ['from' => '2026-01-06', 'closes_on' => '2026-02-05', 'spent' => money(150000), 'estimated_cashback' => money(2250)],
        'can' => ['update' => true, 'pay' => true, 'buy' => true, 'record_fee' => true],
    ])->and($shown['to_pay'])->toMatchArray(['amount' => money(690000), 'minimum' => money(25000), 'due_on' => '2026-01-25', 'days_left' => 15])
        ->and($shown['settings'])->toBe(['limit' => money(5000000), 'statement_day' => 5, 'due_day' => 25, 'min_payment_percent' => '5', 'monthly_interest_rate' => '0',
            'annual_fee' => money(0), 'annual_fee_month' => null, 'late_fee' => money(0), 'cash_advance_fee_percent' => '0', 'reward_type' => 'cashback', 'reward_rate' => '1.5'])
        ->and(($this->client)()->getJson('/api/v1/cards')->assertOk()->assertContract()->json('data'))->toBe([$shown]);

    $statements = ($this->client)()->getJson("/api/v1/accounts/{$card->id}/statements")->assertOk()->assertContract()->json('data');
    expect($statements)->toHaveCount(1)->and($statements[0])->toMatchArray(['period_start_on' => '2025-12-06', 'period_end_on' => '2026-01-05', 'due_on' => '2026-01-25',
        'balance' => money(700000), 'minimum' => money(35000), 'paid' => money(10000), 'left' => money(690000), 'status' => 'partial', 'paid_on' => null]);
});

it('shows a card nobody has set up', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card'], -5000);
    expect(($this->card)($card))->toMatchArray(['settings' => null, 'used' => money(5000), 'available' => null, 'to_pay' => null, 'open_period' => null]);
    ($this->client)()->getJson("/api/v1/accounts/{$card->id}/card/suggestions")->assertOk()->assertContract()->assertExactJson(['data' => []]);
    closeCards($this->workspace);
    expect(statementDays($this->workspace, $card))->toBe([]);

    $cash = Accounts::make($this->workspace);
    foreach (['card', 'statements', 'card/suggestions', 'rewards'] as $path) {
        ($this->client)()->getJson("/api/v1/accounts/{$cash->id}/{$path}")->assertNotFound();
    }
    ($this->client)()->putJson("/api/v1/accounts/{$cash->id}/card", cardTerms())->assertNotFound();
});

it('sets everything at once, and closes the last statement day right away', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card', 'opening_on' => '2026-01-01'], -5000);
    $all = cardTerms(data: ['min_payment_percent' => '7.25', 'monthly_interest_rate' => '3.5', 'annual_fee' => money(30000), 'annual_fee_month' => 6, 'late_fee' => money(10000),
        'cash_advance_fee_percent' => '3', 'reward_type' => 'points', 'reward_rate' => '2']);
    $saved = ($this->client)()->putJson("/api/v1/accounts/{$card->id}/card", $all)->assertOk()->assertContract()->json('data');
    expect($saved['settings'])->toEqual($all)->and($saved['to_pay'])->toMatchArray(['amount' => money(5000), 'minimum' => money(363)])->and($saved['open_period']['estimated_cashback'])->toBeNull();

    // Replaced as a whole. What is closed keeps its days, and has the new least while it is not paid.
    ($this->client)()->putJson("/api/v1/accounts/{$card->id}/card", cardTerms(data: ['statement_day' => 31]))->assertOk()
        ->assertJsonPath('data.settings.monthly_interest_rate', '0')->assertJsonPath('data.to_pay.minimum', money(250))->assertJsonPath('data.open_period.closes_on', '2026-01-31');
    expect(statementDays($this->workspace, $card))->toBe([['2025-12-06', '2026-01-05', '2026-01-25']])
        ->and(logOf($this->workspace, $card->id)->pluck('action')->all())->toBe(['account.created', 'credit_card.updated', 'credit_card.updated']);
    // Saving the same again is nothing new.
    ($this->client)()->putJson("/api/v1/accounts/{$card->id}/card", cardTerms(data: ['statement_day' => 31]))->assertOk();
    expect(logOf($this->workspace, $card->id))->toHaveCount(3)->and(Tenants::within($this->workspace, fn () => CreditCard::query()->count()))->toBe(1);
});

it('corrects the day to pay of the last statement while it is not paid, and of no other', function () {
    $card = cardOf($this->workspace, owes: 10000);
    Carbon::setTestNow('2026-02-06 10:00:00');
    Transactions::expense($this->workspace, $card, 2000, ['occurred_on' => '2026-01-20']);
    closeCards($this->workspace);
    Carbon::setTestNow('2026-02-23 10:00:00');
    Event::fake([CardPaymentDue::class]);
    closeCards($this->workspace);
    Event::assertDispatchedTimes(CardPaymentDue::class, 1);

    $save = fn (array $data) => ($this->client)()->putJson("/api/v1/accounts/{$card->id}/card", cardTerms(data: $data))->assertOk()->assertContract();
    $save(['due_day' => 28, 'min_payment_percent' => '10'])->assertJsonPath('data.to_pay.due_on', '2026-02-28')->assertJsonPath('data.to_pay.minimum', money(1200));
    expect(array_column(statementDays($this->workspace, $card), 2))->toBe(['2026-01-25', '2026-02-28']);
    // It is said again, for the right day.
    Carbon::setTestNow('2026-02-25 10:00:00');
    closeCards($this->workspace);
    closeCards($this->workspace);
    Event::assertDispatchedTimes(CardPaymentDue::class, 2);

    onCard($this->workspace, $card, 12000, '2026-02-25');
    $save(['due_day' => 20]);
    expect(array_column(statementDays($this->workspace, $card), 2))->toBe(['2026-01-25', '2026-02-28']);
});

it('takes what shops gave back off the cashback, and shows what was paid too much as available', function () {
    $card = cardOf($this->workspace, ['reward_type' => 'cashback', 'reward_rate' => '1']);
    $shown = fn (): array => [($now = ($this->card)($card))['available']['amount'], $now['used']['amount'], $now['open_period']['estimated_cashback']['amount']];
    onCard($this->workspace, $card, -50000, '2026-01-08');
    onCard($this->workspace, $card, 20000, '2026-01-09');
    expect($shown())->toBe([5000000 - 30000, 30000, 300]);
    Transactions::transfer($this->workspace, Accounts::make($this->workspace, ['type' => 'bank'], 1000000), $card, 40000, ['occurred_on' => '2026-01-09']);
    expect($shown())->toBe([5010000, 0, 300]);
    onCard($this->workspace, $card, 90000, '2026-01-10');
    expect($shown()[2])->toBe(0);
});

it('refuses settings that make no sense', function (array $data, string $field) {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card']);
    ($this->client)()->putJson("/api/v1/accounts/{$card->id}/card", array_filter(cardTerms(data: $data), fn ($value) => $value !== 'none'))->assertValidationFailed([$field])->assertContract();
})->with([
    [['limit' => 'none'], 'limit'], [['limit' => ['amount' => 0, 'currency' => 'EGP']], 'limit'], [['limit' => ['amount' => 5, 'currency' => 'USD']], 'limit'],
    [['statement_day' => 0], 'statement_day'], [['due_day' => 32], 'due_day'], [['due_day' => '5'], 'due_day'],
    [['min_payment_percent' => '0'], 'min_payment_percent'], [['min_payment_percent' => '100.01'], 'min_payment_percent'], [['min_payment_percent' => 5], 'min_payment_percent'],
    [['monthly_interest_rate' => '-1'], 'monthly_interest_rate'], [['annual_fee' => ['amount' => 5, 'currency' => 'EGP']], 'annual_fee_month'], [['annual_fee_month' => 13], 'annual_fee_month'],
    [['late_fee' => ['amount' => 5, 'currency' => 'USD']], 'late_fee'], [['reward_type' => 'miles'], 'reward_type'], [['reward_rate' => '1.23456'], 'reward_rate'],
]);

it('is for who may change the account or manage cards, and for this workspace only', function () {
    $member = Tenants::member($this->workspace);
    $viewer = Tenants::member($this->workspace, 'viewer');
    $manager = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Cards', ['credit_cards.view', 'credit_cards.manage']));
    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', ['accounts.view']));
    $stranger = Tenants::workspace();
    Features::enable($stranger, 'credit_cards');
    $card = cardOf($this->workspace);
    $path = "/api/v1/accounts/{$card->id}";

    expect(($this->card)($card, $viewer)['can'])->toBe(['update' => false, 'pay' => false, 'buy' => false, 'record_fee' => false])
        ->and(($this->card)($card, $member)['can'])->toBe(['update' => false, 'pay' => true, 'buy' => true, 'record_fee' => true])
        ->and(($this->card)($card, $manager)['can'])->toBe(['update' => true, 'pay' => false, 'buy' => false, 'record_fee' => false]);
    foreach ([$viewer, $member] as $user) {
        ($this->client)($user)->putJson("{$path}/card", cardTerms())->assertApiError(403, 'forbidden');
        ($this->client)($user)->postJson("{$path}/rewards", ['kind' => 'points', 'value' => 5])->assertApiError(403, 'forbidden');
    }
    ($this->client)($viewer)->postJson("{$path}/card/suggestions", ['kind' => 'annual_fee'])->assertApiError(403, 'forbidden');
    ($this->client)($manager)->putJson("{$path}/card", cardTerms())->assertOk();
    // Their own account, without `manage`.
    $theirs = Accounts::make($this->workspace, ['type' => 'credit_card'], as: $member);
    ($this->client)($member)->putJson("/api/v1/accounts/{$theirs->id}/card", cardTerms())->assertOk();

    foreach (['/api/v1/cards', "{$path}/card", "{$path}/statements", "{$path}/card/suggestions", "{$path}/rewards"] as $read) {
        ($this->client)($nobody)->getJson($read)->assertApiError(403, 'forbidden');
        $read === '/api/v1/cards' ? ($this->client)($stranger->owner, $stranger)->getJson($read)->assertOk()->assertExactJson(['data' => []]) : ($this->client)($stranger->owner, $stranger)->getJson($read)->assertNotFound();
    }
    ($this->client)($stranger->owner, $stranger)->putJson("{$path}/card", cardTerms())->assertNotFound();
    Features::disable($this->workspace, 'credit_cards');
    ($this->client)()->getJson('/api/v1/cards')->assertStatus(403);
});

it('is archived, hidden and deleted with its account', function () {
    $card = cardOf($this->workspace);
    $unused = cardOf($this->workspace, account: ['name' => 'Unused']);
    Transactions::expense($this->workspace, $card, 500, ['occurred_on' => '2026-01-02']);
    ($this->client)()->patchJson("/api/v1/accounts/{$unused->id}", ['currency' => 'USD'])->assertApiError(409, 'account_in_use');
    ($this->client)()->deleteJson("/api/v1/accounts/{$unused->id}")->assertNoContent();
    expect(Tenants::within($this->workspace, fn () => CreditCard::query()->pluck('account_id')->all()))->toBe([$card->id])->and(statementDays($this->workspace, $unused))->toBe([]);

    ($this->client)()->postJson("/api/v1/accounts/{$card->id}/archive")->assertOk();
    ($this->client)()->getJson('/api/v1/cards')->assertOk()->assertExactJson(['data' => []]);
    expect(($this->card)($card))->toMatchArray(['can' => ['update' => true, 'pay' => false, 'buy' => false, 'record_fee' => false]])->and(($this->card)($card)['to_pay']['amount'])->toBe(money(500));
    ($this->client)()->putJson("/api/v1/accounts/{$card->id}/card", cardTerms())->assertValidationFailed(['account_id']);
    Carbon::setTestNow('2026-02-10 10:00:00');
    closeCards($this->workspace);
    expect(statementDays($this->workspace, $card))->toHaveCount(1);
});

it('keeps a log of rewards', function () {
    $card = cardOf($this->workspace);
    $path = "/api/v1/accounts/{$card->id}/rewards";
    $add = fn (array $data) => ($this->client)()->postJson($path, $data)->assertContract();
    $first = $add(['kind' => 'cashback', 'value' => 1500, 'earned_on' => '2026-01-03', 'note' => 'December'])->assertCreated()->json('data');
    $second = $add(['kind' => 'points', 'value' => 200])->assertCreated()->json('data');
    expect($second)->toMatchArray(['kind' => 'points', 'value' => 200, 'earned_on' => '2026-01-10', 'note' => null]);
    foreach ([['kind' => 'miles', 'value' => 1], ['kind' => 'points', 'value' => 0], ['kind' => 'points', 'value' => 1.5], ['kind' => 'points', 'value' => 1, 'earned_on' => '2026-01-11'], ['kind' => 'points', 'value' => 1, 'note' => "two\nlines"]] as $wrong) {
        $add($wrong)->assertValidationFailed([array_key_last($wrong) === 'value' && $wrong['kind'] === 'miles' ? 'kind' : array_key_last($wrong)]);
    }
    $page = ($this->client)()->getJson("{$path}?limit=1")->assertOk()->assertContract()->json();
    expect($page['data'])->toBe([$second])->and(($this->client)()->getJson("{$path}?limit=1&cursor={$page['meta']['next_cursor']}")->json('data'))->toBe([$first]);

    // Sent twice, written down once.
    $once = fn (int $value) => ($this->client)()->withHeader('Idempotency-Key', 'one')->postJson($path, ['kind' => 'points', 'value' => $value])->assertContract();
    $third = $once(7)->assertCreated()->json('data');
    expect($once(7)->assertCreated()->json('data'))->toBe($third);
    $once(8)->assertApiError(422, 'idempotency_key_reused');
    ($this->client)()->deleteJson("{$path}/{$third['id']}")->assertNoContent();

    $other = cardOf($this->workspace);
    ($this->client)()->deleteJson("/api/v1/accounts/{$other->id}/rewards/{$first['id']}")->assertNotFound();
    ($this->client)()->deleteJson("{$path}/".strtoupper($first['id']))->assertNoContent();
    ($this->client)()->deleteJson("{$path}/{$first['id']}")->assertNotFound();
    expect(($this->client)()->getJson($path)->json('data'))->toBe([$second])
        ->and(logOf($this->workspace, $card->id)->pluck('action')->all())->toBe(['account.created', 'credit_card.updated', 'credit_card.reward_added', 'credit_card.reward_added', 'credit_card.reward_added', 'credit_card.reward_removed', 'credit_card.reward_removed']);
});

it('is switched on with the first card', function () {
    $workspace = Tenants::workspace();
    $make = fn (array $data) => ($this->client)($workspace->owner, $workspace)->postJson('/api/v1/accounts', ['name' => 'X', 'currency' => $workspace->base_currency, ...$data])->assertCreated()->json('meta.modules_enabled');
    expect($make(['type' => 'bank']))->not->toContain('credit_cards')
        ->and($make(['type' => 'credit_card', 'visibility' => 'private']))->not->toContain('credit_cards')
        ->and(json_encode($make(['type' => 'credit_card'])))->toContain('credit_cards');
});

it('shows what is to pay first on the home page', function () {
    $late = cardOf($this->workspace, ['due_day' => 28], owes: 900);
    $soon = cardOf($this->workspace, owes: 500);
    cardOf($this->workspace);
    $data = ($this->client)()->getJson('/api/v1/dashboard?keys=card_due')->assertOk()->assertContract()->json('widgets.0.data');
    expect($data['count'])->toBe(2)->and(array_column(array_column($data['cards'], 'account'), 'id'))->toBe([$soon->id, $late->id]);
});
