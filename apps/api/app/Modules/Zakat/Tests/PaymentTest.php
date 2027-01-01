<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->travelTo('2027-02-09 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'zakat');
    Metals::own($this->workspace, '2027-02-09', 620000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->bank = Accounts::make($this->workspace, openingBalance: 100000000);
    ($this->client)()->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => '2026-02-18'])->assertOk();
    $this->calculate = fn () => ($this->client)()->postJson('/api/v1/zakat/calculate');
    $this->pay = fn (array $zakat, array $data) => ($this->client)()->postJson("/api/v1/zakat/calculations/{$zakat['id']}/pay", ['account_id' => $this->bank->id, ...$data]);
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('keeps the zakat of a year, and a better one until something is paid', function () {
    // It was due yesterday and nothing is kept yet.
    ($this->client)()->getJson('/api/v1/zakat')->assertJsonPath('data.due_on', '2027-02-08');
    $zakat = ($this->calculate)()->assertCreated()->assertContract()->json('data');
    expect($zakat)->toMatchArray(['due_on' => '2027-02-08', 'calculated_on' => '2027-02-09', 'zakatable' => money(100000000), 'nisab' => money(52700000), 'due' => money(2500000), 'paid' => money(0), 'left' => money(2500000), 'is_paid' => false, 'payments' => []])
        ->and($zakat['counted'])->toBe([['kind' => 'accounts', 'count' => 1, 'amount' => money(100000000)]]);
    Accounts::make($this->workspace, openingBalance: 4000);
    $again = ($this->calculate)()->assertCreated()->json('data');
    expect([$again['id'], $again['due']])->toBe([$zakat['id'], money(2500100)])->and(DB::table('zakat_calculations')->count())->toBe(1);

    $paid = ($this->pay)($zakat, ['amount' => money(100), 'occurred_on' => '2027-02-08'])->assertCreated()->assertContract()->json('data');
    expect($paid)->toMatchArray(['paid' => money(100), 'left' => money(2500000), 'is_paid' => false])
        ->and($paid['payments'][0])->toMatchArray(['amount' => money(100), 'base' => money(100), 'paid_on' => '2027-02-08', 'counts' => true, 'account' => ['id' => $this->bank->id, 'name' => $this->bank->name]]);
    ($this->calculate)()->assertApiError(409, 'zakat_has_payments')->assertContract();
    // The rest, without saying how much. Then this year is done, and the next one is shown.
    ($this->pay)($zakat, [])->assertCreated()->assertJsonPath('data.is_paid', true)->assertJsonPath('data.left', money(0))->assertJsonCount(2, 'data.payments')->assertJsonPath('data.payments.1.amount', money(100));
    ($this->pay)($zakat, [])->assertApiError(409, 'zakat_nothing_left')->assertContract();
    ($this->client)()->getJson('/api/v1/zakat')->assertOk()->assertContract()->assertJsonPath('data.due_on', '2028-01-28')->assertJsonPath('data.calculation', null);
    expect(balanceOf($this->bank))->toBe(100000000 - 2500100);
    ($this->client)()->getJson('/api/v1/zakat/calculations')->assertOk()->assertContract()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_paid', true);
});

it('gives back what is cancelled and follows what is changed', function () {
    $zakat = ($this->calculate)()->json('data');
    $payment = ($this->pay)($zakat, ['amount' => money(1000000)])->assertCreated()->json('data.payments.0');
    $transaction = Tenants::within($this->workspace, fn () => Transaction::query()->with('lines.category')->sole());
    expect([$transaction->id, $transaction->type, $transaction->lines[0]->category->system_key])->toBe([$payment['transaction_id'], 'expense', 'zakat_paid']);
    $now = fn () => ($this->client)()->getJson('/api/v1/zakat')->assertOk()->assertContract()->json('data.calculation');
    ($this->client)()->patchJson("/api/v1/transactions/{$transaction->id}", ['amount' => money(700000)])->assertOk();
    expect($now())->toMatchArray(['paid' => money(700000), 'left' => money(1800000)]);
    ($this->client)()->postJson("/api/v1/transactions/{$transaction->id}/void", ['reason' => 'Mistake'])->assertOk();
    expect($now())->toMatchArray(['paid' => money(0), 'left' => money(2500000), 'payments' => []]);
    // Nothing stands any more, so it can be worked out again.
    ($this->calculate)()->assertCreated();
});

it('refuses a payment that does not fit, and records nothing', function (array $data, string $field) {
    $zakat = ($this->calculate)()->json('data');
    $accounts = ['USD' => Accounts::make($this->workspace, ['currency' => 'USD'])->id, 'HIDDEN' => Accounts::make($this->workspace, ['visibility' => 'private'], as: Tenants::member($this->workspace))->id];
    ($this->pay)($zakat, array_map(fn ($value) => is_string($value) ? $accounts[$value] ?? $value : $value, $data))->assertApiError(422, 'validation_failed')->assertContract()->assertJsonPath('error.details.fields', fn (array $fields) => isset($fields[$field]));
    expect(DB::table('transactions')->count())->toBe(0)->and(DB::table('zakat_payments')->count())->toBe(0);
})->with([
    [['amount' => money(2500001)], 'amount'], [['amount' => money(0)], 'amount'], [['amount' => money(5, 'USD')], 'amount'], [['account_id' => 'USD'], 'amount'], [['account_id' => 'HIDDEN'], 'account_id'],
    [['account_id' => 'x'], 'account_id'], [['occurred_on' => '2027-02-10'], 'occurred_on'],
]);

it('is paid from an account of another currency, as near as that comes', function () {
    Rates::feed('2027-02-01', ['EGP' => '50']);
    $zakat = ($this->calculate)()->json('data');
    DB::table('zakat_calculations')->update(['due_amount' => 1461875]);
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD'], 100000);
    // 292.375 dollars: 292.38 are 14,619.00 pounds.
    ($this->pay)($zakat, ['account_id' => $dollars->id, 'amount' => money(29239, 'USD')])->assertApiError(422, 'validation_failed');
    ($this->pay)($zakat, ['account_id' => $dollars->id, 'amount' => money(29238, 'USD')])->assertCreated()->assertJsonPath('data.is_paid', true)->assertJsonPath('data.paid', money(1461900))->assertJsonPath('data.left', money(0));
});

it('waits with a payment that waits for an approval', function () {
    $zakat = ($this->calculate)()->json('data');
    $rule = new class implements PostingRule
    {
        public function holdsBack(Transaction $transaction): bool
        {
            return true;
        }

        public function heldBack(Transaction $transaction): void {}
    };
    app()->instance($rule::class, $rule);
    app(PostingRules::class)->register('approvals', $rule::class);
    ($this->pay)($zakat, ['amount' => money(2000000)])->assertCreated()->assertContract()->assertJsonPath('data.waiting', money(2000000))->assertJsonPath('data.paid', money(0))->assertJsonPath('data.payments.0.counts', false);
    ($this->pay)($zakat, ['amount' => money(500001)])->assertApiError(422, 'validation_failed');
    ($this->pay)($zakat, [])->assertCreated()->assertJsonPath('data.waiting', money(2500000));
    ($this->pay)($zakat, [])->assertApiError(409, 'zakat_nothing_left');
});

it('owes nothing below the nisab, and keeps that too', function () {
    Metals::own($this->workspace, '2027-02-09', 2000000);
    $zakat = ($this->calculate)()->assertCreated()->assertJsonPath('data.due', money(0))->assertJsonPath('data.is_paid', false)->json('data');
    ($this->pay)($zakat, ['amount' => money(1)])->assertApiError(409, 'zakat_nothing_left');
    // It was the wrong price. What is kept for the year is put right, and no year is taken early.
    ($this->client)()->getJson('/api/v1/zakat')->assertJsonPath('data.due_on', '2027-02-08')->assertJsonPath('data.calculation.id', $zakat['id']);
    Metals::own($this->workspace, '2027-02-09', 620000);
    ($this->calculate)()->assertCreated()->assertJsonPath('data.id', $zakat['id'])->assertJsonPath('data.due_on', '2027-02-08')->assertJsonPath('data.due', money(2500000));
});

it('leaves a year of nothing after a month, and asks again on the next day', function () {
    Metals::own($this->workspace, '2027-02-09', 2000000);
    ($this->calculate)()->assertCreated()->assertJsonPath('data.due', money(0));
    $dueOn = fn () => ($this->client)()->getJson('/api/v1/zakat')->assertOk()->assertContract()->json('data.due_on');
    $this->travelTo('2027-03-11 09:00:00');
    expect($dueOn())->toBe('2028-01-28');
    // Looked at before its day: that says nothing of the day itself.
    ($this->calculate)()->assertCreated()->assertJsonPath('data.due_on', '2028-01-28')->assertJsonPath('data.due', money(0));
    $this->travelTo('2028-02-27 21:00:00');
    expect($dueOn())->toBe('2028-01-28');
    ($this->calculate)()->assertCreated()->assertJsonPath('data.calculated_on', '2028-02-27');
    $this->travelTo('2028-02-28 21:00:00');
    expect($dueOn())->toBe('2029-01-16');
});

it('asks for no year twice when the calendar is changed', function () {
    $zakat = ($this->calculate)()->json('data');
    ($this->pay)($zakat, [])->assertCreated()->assertJsonPath('data.is_paid', true);
    ($this->client)()->putJson('/api/v1/zakat/profile', ['calendar' => 'gregorian'])->assertOk();
    // The day of this year by the other calendar is still to come, and it is paid.
    ($this->client)()->getJson('/api/v1/zakat')->assertOk()->assertJsonPath('data.due_on', '2027-02-18')->assertJsonPath('data.calculation.is_paid', true);
    ($this->calculate)()->assertApiError(409, 'zakat_has_payments');
    $this->travelTo('2027-02-20 09:00:00');
    ($this->client)()->getJson('/api/v1/zakat')->assertOk()->assertJsonPath('data.due_on', '2028-02-18')->assertJsonPath('data.calculation', null);
    expect(DB::table('zakat_calculations')->count())->toBe(1);
});

it('moves what is not paid to the day of the other calendar', function () {
    $zakat = ($this->calculate)()->json('data');
    ($this->client)()->putJson('/api/v1/zakat/profile', ['calendar' => 'gregorian'])->assertOk();
    ($this->calculate)()->assertCreated()->assertJsonPath('data.id', $zakat['id'])->assertJsonPath('data.due_on', '2027-02-18')->assertJsonPath('data.due', money(2577000));
});

it('tells nothing of what happens to a payment after its account was hidden', function (array $then) {
    $karim = Tenants::member($this->workspace);
    $his = Accounts::make($this->workspace, openingBalance: 100000, as: $karim);
    $zakat = ($this->calculate)()->json('data');
    $id = ($this->pay)($zakat, ['account_id' => $his->id, 'amount' => money(500)])->assertCreated()->json('data.payments.0.transaction_id');
    // Seen, it follows.
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(700), 'occurred_on' => '2027-02-08'])->assertOk();
    ($this->client)($karim)->patchJson("/api/v1/accounts/{$his->id}", ['visibility' => 'private'])->assertOk();
    $now = fn () => ($this->client)()->getJson('/api/v1/zakat/calculations')->assertOk()->assertContract()->json('data.0');
    $before = $now();
    expect($before['paid'])->toBe(money(700))->and($before['payments'][0])->toMatchArray(['amount' => money(700), 'paid_on' => '2027-02-08', 'account' => null, 'transaction_id' => null]);
    ($this->client)($karim)->{$then[0]}("/api/v1/transactions/{$id}{$then[1]}", $then[2])->assertOk();
    expect($now())->toBe($before);
    // Shared again, it says what is.
    ($this->client)($karim)->patchJson("/api/v1/accounts/{$his->id}", ['visibility' => 'workspace'])->assertOk();
    expect($now()['paid'])->not->toBe(money(700));
})->with([[['patchJson', '', ['amount' => ['amount' => 99, 'currency' => 'EGP'], 'occurred_on' => '2027-02-02']]], [['postJson', '/void', ['reason' => 'Mistake']]]]);

it('does not keep half a figure', function () {
    Accounts::make($this->workspace, ['currency' => 'USD'], 100);
    ($this->calculate)()->assertApiError(422, 'exchange_rate_missing')->assertContract()->assertJsonPath('error.details.currencies', ['USD']);
    DB::table('metal_prices')->delete();
    ($this->calculate)()->assertApiError(409, 'metal_price_missing')->assertContract();
});

it('is kept for today without a day, and asks for no day long before the profile', function () {
    ($this->client)()->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => '2024-09-01', 'calendar' => 'gregorian'])->assertOk();
    ($this->client)()->getJson('/api/v1/zakat')->assertJsonPath('data.due_on', '2027-09-01');
    ($this->client)()->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => null])->assertOk();
    $id = ($this->calculate)()->assertCreated()->assertJsonPath('data.due_on', '2027-02-09')->json('data.id');
    ($this->client)()->getJson('/api/v1/zakat')->assertJsonPath('data.due_on', null)->assertJsonPath('data.calculation.id', $id);
});

it('records a payment that is sent twice once', function () {
    $zakat = ($this->calculate)()->json('data');
    foreach ([1, 2] as $time) {
        ($this->client)()->withHeader('Idempotency-Key', 'pay-1')->postJson("/api/v1/zakat/calculations/{$zakat['id']}/pay", ['account_id' => $this->bank->id, 'amount' => money(500)])->assertCreated()->assertJsonCount(1, 'data.payments');
    }
    expect(DB::table('zakat_payments')->count())->toBe(1);
});
