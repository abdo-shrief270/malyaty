<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Contacts\Actions\ChangeModuleDue;
use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Events\DueSettled;
use App\Modules\Contacts\Events\DueSettledAmountChanged;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\PaymentCategories;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

beforeEach(function () {
    // Half past midnight of the 16th in Cairo.
    Carbon::setTestNow('2026-03-15 22:30:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->contact = contactOf($this->workspace);
    $this->account = Accounts::make($this->workspace, [], 100000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->make = fn (int $amount = 10000, array $data = [], $user = null): string => ($this->client)($user)->postJson('/api/v1/dues', [...dueData($this->contact, $amount), ...$data])->assertCreated()->json('data.id');
    $this->settle = fn (string $due, array $data = [], $user = null) => ($this->client)($user)->postJson("/api/v1/dues/{$due}/settle", $data);
    $this->pay = fn (string $due, array $data = [], $user = null) => ($this->settle)($due, ['account_id' => $this->account->id, ...$data], $user);
    $this->link = fn (string $due, string $transaction, int $amount, string $currency = 'EGP', $user = null) => ($this->settle)($due, ['transaction_id' => $transaction, 'amount' => money($amount, $currency)], $user);
    $this->show = fn (string $due, $user = null) => ($this->client)($user)->getJson("/api/v1/dues/{$due}")->assertOk()->assertContract();
    $this->void = fn (string $transaction, $user = null) => ($this->client)($user)->postJson("/api/v1/transactions/{$transaction}/void", ['reason' => 'x']);
    // Status, settled, waiting, remaining.
    $this->state = fn (string $due): array => array_map(fn (mixed $value) => is_array($value) ? $value['amount'] : $value, array_values(collect(($this->show)($due)->json('data'))->only(['status', 'settled', 'waiting', 'remaining'])->sortKeysUsing(fn ($a, $b) => array_search($a, ['status', 'settled', 'waiting', 'remaining'], true) <=> array_search($b, ['status', 'settled', 'waiting', 'remaining'], true))->all()));
    $this->rows = fn (): array => Tenants::within($this->workspace, fn () => [DuePayment::query()->count(), Transaction::query()->count()]);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
});

it('records what is paid, in part and then the rest', function (string $direction, string $type, int $balance) {
    $due = ($this->make)(10000, ['direction' => $direction]);
    $category = categoryOf($this->workspace, 'Odds', $type);
    $tag = tagOf($this->workspace, 't');
    $first = ($this->pay)($due, ['amount' => money(4000), 'occurred_on' => '2026-03-10', 'category_id' => strtoupper($category->id), 'description' => 'Half of it', 'tag_ids' => [$tag->id]])->assertCreated()->assertContract();
    $id = $first->json('meta.payment_id');
    $transaction = stored($this->workspace, $first->json('data.payments.0.transaction_id'));

    expect($first->json('data.payments'))->toBe([[
        'id' => $id, 'amount' => money(4000), 'occurred_on' => '2026-03-10', 'status' => 'posted', 'is_hidden' => false, 'transaction_id' => $transaction->id,
        'created_by' => ['id' => $this->owner->id, 'name' => $this->owner->name], 'created_at' => '2026-03-15T22:30:00Z', 'can' => ['remove' => true],
    ]])->and($transaction->only(['type', 'status', 'account_id', 'contact_id', 'occurred_on', 'description', 'source', 'source_ref']))->toBe([
        'type' => $type, 'status' => 'posted', 'account_id' => $this->account->id, 'contact_id' => $this->contact->id, 'occurred_on' => '2026-03-10', 'description' => 'Half of it',
        'source' => 'manual', 'source_ref' => "due_payment:{$id}",
    ])->and($transaction->lines->sole()->category_id)->toBe($category->id)->and(($this->state)($due))->toBe(['partial', 4000, 0, 6000]);
    ($this->show)($due)->assertJsonPath('data', $first->json('data'))->assertJsonPath('data.can', ['update' => true, 'cancel' => false, 'delete' => false, 'settle' => true]);

    // All that is left, today, under the title of the due.
    $second = ($this->pay)($due)->assertCreated()->assertContract()->assertJsonPath('data.status', 'settled')->assertJsonPath('data.can.settle', false);
    $rest = stored($this->workspace, collect($second->json('data.payments'))->firstWhere('id', $second->json('meta.payment_id'))['transaction_id']);
    expect($rest->only(['occurred_on', 'description']))->toBe(['occurred_on' => '2026-03-16', 'description' => 'Dinner'])->and($rest->amount->amount)->toBe(6000)
        ->and(balanceOf($this->account))->toBe($balance)->and($second->json('data.payments.*.amount.amount'))->toEqualCanonicalizing([4000, 6000]);
    ($this->pay)($due)->assertApiError(409, 'due_over_settled')->assertContract()->assertJsonPath('error.details.remaining', money(0));
})->with([
    'owed to us' => ['receivable', 'income', 110000],
    'owed by us' => ['payable', 'expense', 90000],
]);

it('refuses bad input and records nothing', function (array $data, string $field) {
    $due = ($this->make)();
    ($this->pay)($due, $data)->assertValidationFailed([$field])->assertContract();
    expect(($this->rows)())->toBe([0, 0])->and(($this->state)($due))->toBe(['open', 0, 0, 10000]);
})->with([
    'no account' => [['account_id' => null], 'account_id'],
    'no such account' => [['account_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'account_id'],
    'nothing' => [['amount' => ['amount' => 0, 'currency' => 'EGP']], 'amount'],
    'less than nothing' => [['amount' => ['amount' => -1, 'currency' => 'EGP']], 'amount'],
    'a float' => [['amount' => ['amount' => 1.5, 'currency' => 'EGP']], 'amount'],
    'an empty amount' => [['amount' => null], 'amount'],
    'another amount in the same currency' => [['paid' => ['amount' => 9999, 'currency' => 'EGP']], 'paid'],
    'no day' => [['occurred_on' => '2026-02-30'], 'occurred_on'],
    'no such category' => [['category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
    'no such tag' => [['tag_ids' => ['01jabcdefghjkmnpqrstvwxyz0']], 'tag_ids'],
    'a long description' => [['description' => str_repeat('x', 1001)], 'description'],
    'half a rate' => [['fx_typed' => ['rate' => '1']], 'fx_typed'],
    'void' => [['status' => 'void'], 'status'],
    'both ways, by accident' => [['transaction_id' => '01jabcdefghjkmnpqrstvwxyz0', 'amount' => ['amount' => 1, 'currency' => 'EGP']], 'account_id'],
]);

it('refuses to link nothing, or something that is no transaction', function () {
    $due = ($this->make)();
    ($this->settle)($due, ['transaction_id' => '01jabcdefghjkmnpqrstvwxyz0'])->assertValidationFailed(['transaction_id'])->assertContract();
    ($this->settle)($due, ['transaction_id' => '01jabcdefghjkmnpqrstvwxyz0', 'amount' => null])->assertValidationFailed(['amount'])->assertContract();
    ($this->settle)($due, ['transaction_id' => 'x', 'amount' => money(1)])->assertValidationFailed(['transaction_id'])->assertContract();
    ($this->link)($due, '01jabcdefghjkmnpqrstvwxyz0', 1)->assertValidationFailed(['transaction_id'])->assertContract();
    ($this->settle)($due)->assertValidationFailed(['account_id'])->assertContract();
});

it('pays in the currency of the due, and says what moved in an account of another one', function () {
    $due = ($this->make)(10000, ['amount' => money(10000, 'USD')]);
    ($this->pay)($due, ['amount' => money(100)])->assertApiError(422, 'due_currency_mismatch')->assertContract()->assertJsonPath('error.details.currency', 'USD');
    ($this->pay)($due, ['amount' => money(4000, 'USD')])->assertValidationFailed(['paid'])->assertContract();
    ($this->pay)($due, ['amount' => money(4000, 'USD'), 'paid' => money(200000, 'EUR')])->assertValidationFailed(['paid']);
    ($this->pay)($due, ['amount' => money(4000, 'USD'), 'paid' => money(200000)])->assertCreated()->assertContract();
    expect(($this->state)($due))->toBe(['partial', 4000, 0, 6000])->and(balanceOf($this->account))->toBe(300000);

    $dollars = Accounts::make($this->workspace, ['currency' => 'USD']);
    ($this->pay)($due, ['account_id' => $dollars->id])->assertApiError(422, 'exchange_rate_missing')->assertContract();
    ($this->pay)($due, ['account_id' => $dollars->id, 'amount' => money(1000, 'USD'), 'fx_typed' => ['rate' => '50', 'per' => 'USD']])->assertCreated();
    Rates::feed('2026-03-01', ['EGP' => '40']);
    ($this->pay)($due, ['account_id' => $dollars->id])->assertCreated()->assertJsonPath('data.status', 'settled');
    expect(balanceOf($dollars))->toBe(6000);
});

it('counts only what is posted, and never lets more wait than is owed', function () {
    $due = ($this->make)();
    $draft = ($this->pay)($due, ['amount' => money(6000), 'status' => 'draft'])->assertCreated()->assertContract()->json('data.payments.0.transaction_id');
    expect(($this->state)($due))->toBe(['open', 0, 6000, 10000])->and(balanceOf($this->account))->toBe(100000);
    // The list says it, too, without the payments.
    $row = ($this->client)()->getJson('/api/v1/dues')->assertOk()->assertContract()->json('data.0');
    expect($row['waiting'])->toBe(money(6000))->and($row)->not->toHaveKey('payments');

    ($this->pay)($due, ['amount' => money(4001)])->assertApiError(409, 'due_over_settled')->assertContract()->assertJsonPath('error.details.remaining', money(4000));
    // All that is left, which is what nobody pays yet.
    ($this->pay)($due, ['status' => 'pending'])->assertCreated()->assertJsonPath('data.waiting.amount', 10000)->assertJsonPath('data.can.settle', false);

    // A payment that waits is one: the due stays what it is.
    foreach ([['is_cancelled' => true], ['direction' => 'payable'], ['amount' => money(10000, 'USD')], ['contact_id' => contactOf($this->workspace, 'Mona')->id]] as $change) {
        ($this->client)()->patchJson("/api/v1/dues/{$due}", $change)->assertApiError(409, 'due_has_payments')->assertContract();
    }
    ($this->client)()->patchJson("/api/v1/dues/{$due}", ['amount' => money(9999)])->assertValidationFailed(['amount']);
    ($this->client)()->deleteJson("/api/v1/dues/{$due}")->assertApiError(409, 'due_has_payments');

    ($this->client)()->postJson("/api/v1/transactions/{$draft}/post")->assertOk();
    expect(($this->state)($due))->toBe(['partial', 6000, 4000, 4000]);
    ($this->client)()->patchJson("/api/v1/dues/{$due}", ['amount' => money(12000), 'title' => 'Two dinners'])->assertOk()->assertContract();
    expect(($this->state)($due))->toBe(['partial', 6000, 4000, 6000]);
});

it('waits when a rule holds the payment back, and counts it once it is approved', function () {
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
    $due = ($this->make)();
    ($this->pay)($due)->assertCreated()->assertContract()->assertJsonPath('data.payments.0.status', 'pending')->assertJsonPath('data.status', 'open')->assertJsonPath('data.waiting.amount', 10000);
});

it('follows a transaction that is voided, one by one and many at once', function () {
    [$one, $two] = [($this->make)(), ($this->make)()];
    $a = ($this->pay)($one)->json('data.payments.0.transaction_id');
    $b = ($this->pay)($two, ['amount' => money(100)])->json('data.payments.0.transaction_id');
    $c = ($this->pay)($two, ['status' => 'draft'])->json('data.payments.0.transaction_id');
    $c = Tenants::within($this->workspace, fn () => Transaction::query()->where('status', 'draft')->sole()->id);
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$c], 'action' => 'post'])->assertOk();
    expect(($this->state)($two))->toBe(['settled', 10000, 0, 0]);

    ($this->void)($a)->assertOk()->assertContract();
    expect(($this->state)($one))->toBe(['open', 0, 0, 10000]);
    // It stays in the history, and does not count.
    ($this->show)($one)->assertJsonPath('data.payments.0.status', 'void')->assertJsonPath('data.can', ['update' => true, 'cancel' => true, 'delete' => true, 'settle' => true]);
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$b, $c], 'action' => 'void', 'reason' => 'x'])->assertOk()->assertContract();
    expect(($this->state)($two))->toBe(['open', 0, 0, 10000]);
    ($this->pay)($two)->assertCreated()->assertJsonPath('data.status', 'settled')->assertJsonCount(3, 'data.payments');
});

it('takes the payment along when its draft is deleted', function () {
    $due = ($this->make)();
    $draft = ($this->pay)($due, ['status' => 'draft'])->json('data.payments.0');
    ($this->client)()->deleteJson("/api/v1/transactions/{$draft['transaction_id']}")->assertNoContent();
    ($this->show)($due)->assertJsonPath('data.payments', [])->assertJsonPath('data.waiting.amount', 0);
    expect(logOf($this->workspace, $due)->pluck('action')->all())->toBe(['due.created', 'due.payment_added', 'due.payment_removed']);
    ($this->client)()->deleteJson("/api/v1/dues/{$due}")->assertNoContent();
});

it('takes a payment off, and leaves the transaction as it is', function () {
    $due = ($this->make)();
    $payment = ($this->pay)($due)->json('data.payments.0');
    $url = "/api/v1/dues/{$due}/payments/";
    // A payment of another due, which has one of its own.
    ($this->pay)($other = ($this->make)())->assertCreated();
    ($this->client)()->deleteJson("/api/v1/dues/{$other}/payments/{$payment['id']}")->assertApiError(404, 'not_found')->assertContract();
    expect(($this->state)($due))->toBe(['settled', 10000, 0, 0])->and(($this->state)($other))->toBe(['settled', 10000, 0, 0]);
    ($this->client)()->deleteJson($url.strtoupper($payment['id']))->assertNoContent()->assertContract();
    ($this->client)()->deleteJson($url.$payment['id'])->assertApiError(404, 'not_found')->assertContract();
    expect(($this->state)($due))->toBe(['open', 0, 0, 10000])->and(balanceOf($this->account))->toBe(120000)->and(stored($this->workspace, $payment['transaction_id'])->status)->toBe('posted');
    // Free again, for the right due or this one.
    ($this->client)()->patchJson("/api/v1/transactions/{$payment['transaction_id']}", ['amount' => money(9000)])->assertOk();
    ($this->link)($due, $payment['transaction_id'], 9000)->assertCreated()->assertJsonPath('data.status', 'partial');
});

it('links what is recorded already, and gives it the contact', function () {
    [$one, $two] = [($this->make)(), ($this->make)()];
    $salary = Transactions::income($this->workspace, $this->account, 15000);
    $answer = ($this->link)($one, strtoupper($salary->id), 10000)->assertCreated()->assertContract()->assertJsonPath('data.status', 'settled')->assertJsonPath('data.payments.0.transaction_id', $salary->id);
    expect($answer->json('data.payments.0.id'))->toBe($answer->json('meta.payment_id'))->and(stored($this->workspace, $salary)->contact_id)->toBe($this->contact->id)->and(balanceOf($this->account))->toBe(115000);

    // The rest of it pays another one, and no more than the rest.
    ($this->link)($two, $salary->id, 5001)->assertApiError(409, 'transaction_over_used')->assertContract()->assertJsonPath('error.details.remaining', money(5000));
    ($this->link)($two, $salary->id, 3000)->assertCreated();
    ($this->link)($two, $salary->id, 1)->assertApiError(409, 'transaction_already_linked')->assertContract();
    ($this->link)($one, $salary->id, 1)->assertApiError(409, 'due_over_settled');
    // Voiding it takes back both.
    ($this->void)($salary->id)->assertOk();
    expect(($this->state)($one))->toBe(['open', 0, 0, 10000])->and(($this->state)($two))->toBe(['open', 0, 0, 10000]);

    $draft = Transactions::income($this->workspace, $this->account, 500, ['status' => 'draft']);
    ($this->link)($two, $draft->id, 500)->assertCreated()->assertJsonPath('data.waiting.amount', 500)->assertJsonPath('data.settled.amount', 0);
});

it('links as much as fits when no amount is given', function () {
    $income = Transactions::income($this->workspace, $this->account, 15000);
    $link = fn (string $due, string $transaction) => ($this->settle)($due, ['transaction_id' => $transaction]);
    $link($one = ($this->make)(), $income->id)->assertCreated()->assertContract()->assertJsonPath('data.status', 'settled')->assertJsonPath('data.payments.0.amount', money(10000));
    $link($two = ($this->make)(), $income->id)->assertCreated()->assertJsonPath('data.payments.0.amount', money(5000))->assertJsonPath('data.remaining', money(5000));

    // Nothing is left of the transaction, or of the due.
    $link(($this->make)(), $income->id)->assertApiError(409, 'transaction_over_used')->assertContract()->assertJsonPath('error.details.remaining', money(0));
    $other = Transactions::income($this->workspace, $this->account, 200000);
    $link($one, $other->id)->assertApiError(409, 'due_over_settled')->assertContract()->assertJsonPath('error.details.remaining', money(0));
    // What waits is taken.
    ($this->pay)($two, ['amount' => money(1000), 'status' => 'draft'])->assertCreated();
    $link($two, $other->id)->assertCreated()->assertJsonPath('data.settled', money(9000))->assertJsonPath('data.waiting', money(1000));

    // Nobody but the person knows what pounds are worth in dollars.
    $dollars = ($this->make)(10000, ['amount' => money(10000, 'USD')]);
    $third = Transactions::income($this->workspace, $this->account, 200000);
    $link($dollars, $third->id)->assertValidationFailed(['amount'])->assertContract()->assertJsonPath('error.details.fields.amount.0', __('contacts::errors.amount_needed', ['currency' => 'USD']));
    ($this->link)($dollars, $third->id, 4000, 'USD')->assertCreated();
});

it('links only what can have paid the due', function () {
    $due = ($this->make)();
    $owed = ($this->make)(10000, ['direction' => 'payable']);
    [$out] = Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), 100);
    $void = Transactions::income($this->workspace, $this->account);
    ($this->void)($void->id);
    $refused = [
        [$due, Transactions::expense($this->workspace, $this->account)->id, 'transaction_wrong_way_receivable'],
        [$owed, Transactions::income($this->workspace, $this->account)->id, 'transaction_wrong_way_payable'],
        [$owed, $out->id, 'transaction_is_transfer'],
        [$due, $void->id, 'transaction_is_void'],
        [$due, Transactions::income($this->workspace, $this->account, 100, ['contact_id' => contactOf($this->workspace, 'Mona')->id])->id, 'transaction_of_other_contact'],
    ];
    foreach ($refused as [$id, $transaction, $message]) {
        ($this->link)($id, $transaction, 1)->assertValidationFailed(['transaction_id'])->assertContract()->assertJsonPath('error.details.fields.transaction_id.0', __("contacts::errors.{$message}"));
    }
    expect(($this->rows)()[0])->toBe(0);
});

it('takes the whole of a transaction in another currency', function () {
    [$dollars, $pounds] = [($this->make)(10000, ['amount' => money(10000, 'USD')]), ($this->make)()];
    $income = Transactions::income($this->workspace, $this->account, 200000);
    ($this->link)($dollars, $income->id, 4000, 'USD')->assertCreated()->assertJsonPath('data.settled', money(4000, 'USD'));
    ($this->link)($pounds, $income->id, 1)->assertApiError(409, 'transaction_over_used')->assertJsonPath('error.details.remaining', money(0));

    $other = Transactions::income($this->workspace, $this->account, 200000);
    ($this->link)($pounds, $other->id, 1)->assertCreated();
    ($this->link)($dollars, $other->id, 1, 'USD')->assertApiError(409, 'transaction_over_used')->assertContract();
});

it('keeps what the payment was, and lets the rest be changed', function (string $status) {
    $due = ($this->make)();
    $id = ($this->pay)($due, ['status' => $status])->json('data.payments.0.transaction_id');
    $url = "/api/v1/transactions/{$id}";
    ($this->client)()->getJson($url)->assertOk()->assertContract()->assertJsonPath('data.in_use_by', ['module' => 'contacts', 'message' => __('contacts::errors.transaction_pays_due')]);
    foreach ([['amount' => money(1)], ['type' => 'expense'], ['account_id' => Accounts::make($this->workspace)->id], ['contact_id' => contactOf($this->workspace, 'Mona')->id], ['contact_id' => null]] as $change) {
        ($this->client)()->patchJson($url, $change)->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'contacts');
    }
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$id], 'action' => 'set_contact', 'contact_id' => null])->assertContract();
    ($this->client)()->patchJson($url, ['description' => 'x', 'occurred_on' => '2026-03-01', 'lines' => [['amount' => money(1)], ['amount' => money(9999)]]])->assertOk();
    expect(stored($this->workspace, $id)->contact_id)->toBe($this->contact->id);
    ($this->show)($due)->assertJsonPath('data.payments.0.occurred_on', '2026-03-01')->assertJsonPath('data.payments.0.status', $status);
})->with(['posted', 'draft']);

it('refuses a due that is cancelled, or whose contact is archived', function () {
    $due = ($this->make)();
    $income = Transactions::income($this->workspace, $this->account, 100);
    ($this->client)()->patchJson("/api/v1/dues/{$due}", ['is_cancelled' => true])->assertOk()->assertJsonPath('data.can.settle', false);
    ($this->pay)($due)->assertApiError(409, 'due_cancelled')->assertContract();
    ($this->link)($due, $income->id, 1)->assertApiError(409, 'due_cancelled')->assertContract();
    ($this->client)()->patchJson("/api/v1/dues/{$due}", ['is_cancelled' => false])->assertOk();

    ($this->client)()->patchJson("/api/v1/contacts/{$this->contact->id}", ['is_archived' => true])->assertOk();
    ($this->pay)($due)->assertApiError(409, 'contact_is_archived')->assertContract();
    // Linked it can be: nothing new is recorded with the contact.
    ($this->link)($due, $income->id, 100)->assertCreated();
    expect(stored($this->workspace, $income)->contact_id)->toBeNull();
});

it('settles the due of a record and tells its module about every payment', function () {
    $heard = [];
    Event::listen(DueSettledAmountChanged::class, function (DueSettledAmountChanged $event) use (&$heard) {
        $heard[] = $event;
    });
    Event::listen(DueSettled::class, function () use (&$heard) {
        $heard[] = 'settled';
    });
    $due = Tenants::within($this->workspace, fn () => app(CreateModuleDue::class)->handle(Due::INVOICE, contactOf($this->workspace, 'Invoice'), $this->contact->id, Due::RECEIVABLE, 'Invoice 7', Money::of(10000, 'EGP')), as: $this->owner);

    $kinds = function () use (&$heard): array {
        return array_map(fn (mixed $event) => is_string($event) ? $event : 'changed', $heard);
    };
    ($this->pay)($due->id, ['amount' => money(4000)])->assertCreated();
    ($this->pay)($due->id, ['status' => 'draft'])->assertCreated();
    expect($kinds())->toBe(['changed']);
    $draft = Tenants::within($this->workspace, fn () => Transaction::query()->where('status', 'draft')->sole()->id);
    ($this->client)()->postJson("/api/v1/transactions/{$draft}/post")->assertOk();
    expect($kinds())->toBe(['changed', 'changed', 'settled']);
    ($this->client)()->patchJson("/api/v1/transactions/{$draft}", ['description' => 'x', 'occurred_on' => '2026-03-01'])->assertOk();
    expect($heard)->toHaveCount(3);
    ($this->void)($draft)->assertOk();
    ($this->pay)($due->id)->assertCreated();
    expect($kinds())->toBe(['changed', 'changed', 'settled', 'changed', 'changed', 'settled']);
    // Its module cannot lower it below what is paid either.
    expect(fn () => Tenants::within($this->workspace, fn () => app(ChangeModuleDue::class)->handle($due, ['amount' => Money::of(9999, 'EGP')]), as: $this->owner))->toThrow(ApiException::class);
});

it('needs the due to change and transactions to record', function () {
    $viewer = Tenants::member($this->workspace, 'viewer');
    $member = Tenants::member($this->workspace);
    $due = ($this->make)();
    $own = ($this->make)(10000, [], $member);
    foreach ([$viewer, $member] as $user) {
        ($this->pay)($due, [], $user)->assertApiError(403, 'forbidden')->assertContract();
        ($this->show)($due, $user)->assertJsonPath('data.can.settle', false);
    }
    $payment = ($this->pay)($own, [], $member)->assertCreated()->json('meta.payment_id');
    ($this->client)($viewer)->deleteJson("/api/v1/dues/{$own}/payments/{$payment}")->assertApiError(403, 'forbidden')->assertContract();
    ($this->show)($own, $viewer)->assertJsonPath('data.payments.0.can.remove', false);

    // One who keeps the dues and records nothing.
    $keeper = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Keeper', ['dues.view', 'dues.update', 'dues.manage', 'contacts.view', 'transactions.view']));
    ($this->pay)($due, [], $keeper)->assertApiError(403, 'forbidden');
    ($this->show)($due, $keeper)->assertJsonPath('data.can.settle', false);
    ($this->client)($keeper)->deleteJson("/api/v1/dues/{$own}/payments/{$payment}")->assertNoContent();

    // One who records and does not see what is recorded.
    $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Blind', ['dues.view', 'dues.update', 'dues.manage', 'contacts.view', 'transactions.create', 'accounts.view']));
    $income = Transactions::income($this->workspace, $this->account, 100);
    ($this->link)($due, $income->id, 1, user: $blind)->assertApiError(403, 'forbidden')->assertContract();
    ($this->pay)($due, [], $blind)->assertCreated()->assertJsonPath('data.payments.0.is_hidden', true)->assertJsonPath('data.payments.0.transaction_id', null);
});

it('links a transaction one may see and not change, which keeps being without a contact', function () {
    $member = Tenants::member($this->workspace);
    $due = ($this->make)(10000, [], $member);
    $income = Transactions::income($this->workspace, $this->account, 100);
    ($this->link)($due, $income->id, 100, user: $member)->assertCreated();
    expect(stored($this->workspace, $income)->contact_id)->toBeNull();
});

it('shows of a payment from a private account the amount and the day, and nothing else', function () {
    $member = Tenants::member($this->workspace, 'admin');
    $safe = Accounts::make($this->workspace, ['name' => 'Hidden safe', 'visibility' => 'private'], as: $member);
    $due = ($this->make)();
    $mine = ($this->settle)($due, ['account_id' => $safe->id, 'amount' => money(3000), 'description' => 'Sold the ring'], $member)->assertCreated()->assertContract()->json('data.payments.0');
    expect($mine['is_hidden'])->toBeFalse()->and($mine['transaction_id'])->not->toBeNull();

    $theirs = ['id' => $mine['id'], 'amount' => money(3000), 'occurred_on' => '2026-03-16', 'status' => 'posted', 'is_hidden' => true, 'transaction_id' => null, 'created_by' => null, 'created_at' => '2026-03-15T22:30:00Z', 'can' => ['remove' => true]];
    $hides = fn (string $body) => expect($body)->not->toContain($mine['transaction_id'])->not->toContain($safe->id)->not->toContain('Hidden safe')->not->toContain('Sold the ring');
    $shown = ($this->show)($due)->assertJsonPath('data.payments', [$theirs])->assertJsonPath('data.settled.amount', 3000);
    $hides($shown->getContent());
    $hides(($this->client)()->getJson('/api/v1/dues')->getContent());
    $hides(($this->pay)($due, ['amount' => money(1)])->assertCreated()->getContent());
    $hides(json_encode(Tenants::within($this->workspace, fn () => ActivityLog::query()->visibleTo($this->owner->id)->get()->toArray())));

    // Neither the account nor what is in it can be used by others, and nothing says that they exist.
    $secret = Transactions::income($this->workspace, $safe, 500, as: $member);
    $unknown = fn (string $id) => ($this->link)($due, $id, 1)->assertValidationFailed(['transaction_id'])->json('error.details');
    expect($unknown($secret->id))->toBe($unknown('01jabcdefghjkmnpqrstvwxyz0'));
    $noAccount = fn (string $id) => ($this->settle)($due, ['account_id' => $id])->assertValidationFailed(['account_id'])->json('error.details');
    expect($noAccount($safe->id))->toBe($noAccount('01jabcdefghjkmnpqrstvwxyz0'));

    // It goes with the account.
    ($this->client)($member)->patchJson("/api/v1/accounts/{$safe->id}", ['visibility' => 'workspace'])->assertOk();
    expect(collect(($this->show)($due)->json('data.payments'))->firstWhere('id', $mine['id']))->toBe($mine);
    ($this->client)($member)->patchJson("/api/v1/accounts/{$safe->id}", ['visibility' => 'private'])->assertOk();
    expect(collect(($this->show)($due)->json('data.payments'))->firstWhere('id', $mine['id']))->toBe($theirs);

    // The due is theirs to put right.
    ($this->client)()->deleteJson("/api/v1/dues/{$due}/payments/{$mine['id']}")->assertNoContent();
    expect(stored($this->workspace, $mine['transaction_id'])->status)->toBe('posted');
});

it('says in the log what was paid from a private account, and not who did it', function () {
    $payer = Tenants::member($this->workspace, 'admin');
    $payer->forceFill(['name' => 'Payer Nobody Knows'])->save();
    $reader = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Auditor', ['tenancy.manage', 'dues.view', 'dues.update', 'dues.manage', 'transactions.view', 'transactions.manage', 'accounts.view', 'accounts.manage']));
    $safe = Accounts::make($this->workspace, ['name' => 'Hidden safe', 'visibility' => 'private'], as: $payer);
    $due = ($this->make)(50000);
    $log = fn (): array => ($this->client)($reader)->getJson('/api/v1/activity?limit=100')->assertOk()->assertContract()->json('data');
    // What the reader gets to see of a step: [action, who], the first one first.
    $says = function (Closure $step) use ($log): array {
        $known = array_column($log(), 'id');
        $step();

        return array_reverse(array_values(array_filter($log(), fn (array $entry) => ! in_array($entry['id'], $known, true))));
    };
    $actors = fn (array $entries): array => array_map(fn (array $entry) => [$entry['action'], $entry['user']['id'] ?? null], $entries);
    $hides = function (Closure $step, array $actions) use ($says, $actors, $payer, $safe): void {
        $entries = $says($step);
        expect($actors($entries))->toBe(array_map(fn (string $action) => [$action, null], $actions))
            ->and(json_encode($entries))->not->toContain($payer->id)->not->toContain($payer->name)->not->toContain($safe->id);
        // Nor is it in the row, where only the database shows it.
        $rows = Tenants::within($this->workspace, fn () => ActivityLog::query()->whereKey(array_column($entries, 'id'))->get());
        expect($rows->flatMap(fn (ActivityLog $row) => [$row->user_id, $row->ip, $row->user_agent])->filter()->all())->toBe([]);
    };
    $payment = fn (string $status): DuePayment => Tenants::within($this->workspace, fn () => DuePayment::query()->with('transaction')->get()->last(fn (DuePayment $payment) => $payment->transaction->status === $status && $payment->transaction->isPrivate()));
    $private = ['account_id' => $safe->id, 'amount' => money(3000)];
    $url = '/api/v1/transactions/';

    $hides(fn () => ($this->client)($payer)->postJson("/api/v1/dues/{$due}/settle", $private, ['Idempotency-Key' => 'one'])->assertCreated(), ['due.payment_added', 'due.updated']);
    $this->flushHeaders();
    $hides(fn () => ($this->void)($payment('posted')->transaction_id, $payer)->assertOk(), ['due.updated']);
    $hides(fn () => ($this->settle)($due, [...$private, 'status' => 'draft'], $payer)->assertCreated(), ['due.payment_added']);
    $hides(fn () => ($this->client)($payer)->postJson($url.$payment('draft')->transaction_id.'/post')->assertOk(), ['due.updated']);
    $hides(fn () => ($this->client)($payer)->deleteJson("/api/v1/dues/{$due}/payments/{$payment('posted')->id}")->assertNoContent(), ['due.payment_removed', 'due.updated']);
    ($this->settle)($due, [...$private, 'status' => 'draft'], $payer);
    $hides(fn () => ($this->client)($payer)->deleteJson($url.$payment('draft')->transaction_id)->assertNoContent(), ['due.payment_removed']);
    $income = Transactions::income($this->workspace, $safe, 700, as: $payer);
    $hides(fn () => ($this->link)($due, $income->id, 700, user: $payer)->assertCreated(), ['due.payment_added', 'due.updated']);

    // Voided together with a shared one: one entry of the due stands for both.
    $shared = ($this->pay)($due, ['amount' => money(100)], $payer)->assertCreated()->json('meta.payment_id');
    $shared = Tenants::within($this->workspace, fn () => DuePayment::query()->findOrFail($shared)->transaction_id);
    $entries = $says(fn () => ($this->client)($payer)->postJson($url.'bulk', ['ids' => [$shared, $income->id], 'action' => 'void', 'reason' => 'x'])->assertOk());
    expect($actors($entries))->toEqualCanonicalizing([['transaction.voided', $payer->id], ['due.updated', null]]);

    // Somebody else who takes it off is named, and so is whoever pays from a shared account.
    ($this->settle)($due, $private, $payer)->assertCreated();
    expect($actors($says(fn () => ($this->client)($reader)->deleteJson("/api/v1/dues/{$due}/payments/{$payment('posted')->id}")->assertNoContent())))->toBe([['due.payment_removed', $reader->id], ['due.updated', $reader->id]])
        ->and($actors($says(fn () => ($this->pay)($due, ['amount' => money(100)], $payer)->assertCreated())))->toBe([['transaction.created', $payer->id], ['due.payment_added', $payer->id], ['due.updated', $payer->id]]);
});

it('lets the owner of a transaction take it back from a due of somebody else', function () {
    [$mine, $theirs, $third] = [Tenants::member($this->workspace), Tenants::member($this->workspace), Tenants::member($this->workspace)];
    $account = Accounts::make($this->workspace, [], as: $mine);
    $income = Transactions::income($this->workspace, $account, 5000, as: $mine);
    $due = ($this->make)(10000, [], $theirs);
    $payment = ($this->link)($due, $income->id, 5000, user: $theirs)->assertCreated()->json('meta.payment_id');
    $url = "/api/v1/dues/{$due}/payments/{$payment}";
    $removes = fn ($user) => ($this->show)($due, $user)->json('data.payments.0.can.remove');
    expect([$removes($mine), $removes($theirs), $removes($third)])->toBe([true, true, false]);

    ($this->client)($mine)->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => 'private'])->assertOk();
    ($this->client)($mine)->patchJson("/api/v1/transactions/{$income->id}", ['amount' => money(4000)])->assertApiError(409, 'transaction_in_use');
    expect([$removes($mine), $removes($theirs), $removes($third)])->toBe([true, true, false]);
    // The same for one that is there and one that is not.
    ($this->client)($third)->deleteJson($url)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($third)->deleteJson("/api/v1/dues/{$due}/payments/01jabcdefghjkmnpqrstvwxyz0")->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($mine)->deleteJson($url)->assertNoContent()->assertContract();
    ($this->client)($mine)->patchJson("/api/v1/transactions/{$income->id}", ['amount' => money(4000)])->assertOk();
    // Only that: the due is not theirs to pay or change.
    ($this->settle)($due, ['transaction_id' => $income->id], $mine)->assertApiError(403, 'forbidden');
});

it('does not say more about a transaction than its reader may know when it is used up', function () {
    $member = Tenants::member($this->workspace, 'admin');
    [$one, $two] = [($this->make)(), ($this->make)()];
    $income = Transactions::income($this->workspace, $this->account, 5000, as: $member);
    ($this->link)($one, $income->id, 5000)->assertCreated();
    $body = ($this->link)($two, $income->id, 1, user: $member)->assertApiError(409, 'transaction_over_used')->json('error.details');
    expect($body)->toBe(['remaining' => money(0)]);
});

it('does not exist in another workspace', function () {
    $due = ($this->make)();
    $payment = ($this->pay)($due, ['amount' => money(1)])->json('meta.payment_id');
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $client = fn () => Tenants::as($this, $other->owner, $other);
    $account = Accounts::make($other);
    $client()->postJson("/api/v1/dues/{$due}/settle", ['account_id' => $account->id])->assertApiError(404, 'not_found')->assertContract();
    $client()->deleteJson("/api/v1/dues/{$due}/payments/{$payment}")->assertApiError(404, 'not_found')->assertContract();
    // Nor do their account, category, tag and transaction in ours.
    ($this->pay)($due, ['account_id' => $account->id])->assertValidationFailed(['account_id']);
    ($this->pay)($due, ['category_id' => categoryOf($other, 'x', 'income')->id])->assertValidationFailed(['category_id']);
    ($this->pay)($due, ['tag_ids' => [tagOf($other, 'x')->id]])->assertValidationFailed(['tag_ids']);
    ($this->link)($due, Transactions::income($other, $account)->id, 1)->assertValidationFailed(['transaction_id']);
});

it('writes a payment in the log of the due, without the transaction', function () {
    $due = ($this->make)();
    $payment = ($this->pay)($due, ['amount' => money(4000)])->json('meta.payment_id');
    ($this->client)()->deleteJson("/api/v1/dues/{$due}/payments/{$payment}")->assertNoContent();
    $entries = logOf($this->workspace, $due)->whereIn('action', ['due.payment_added', 'due.payment_removed'])->values();
    expect($entries->pluck('action')->all())->toBe(['due.payment_added', 'due.payment_removed'])->and($entries->pluck('user_id')->unique()->all())->toBe([$this->owner->id]);
    foreach ($entries as $entry) {
        expect($entry->changes)->toEqual(['payment_id' => $payment, 'amount' => 4000, 'currency' => 'EGP']);
    }
});

it('pays once for one key', function () {
    $due = ($this->make)();
    $send = fn (int $amount) => ($this->client)()->postJson("/api/v1/dues/{$due}/settle", ['account_id' => $this->account->id, 'amount' => money($amount)], ['Idempotency-Key' => 'one']);
    $first = $send(100)->assertCreated();
    expect($send(100)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->json())->toBe($first->json());
    $send(200)->assertApiError(422, 'idempotency_key_reused')->assertContract();
    expect(($this->rows)())->toBe([1, 1])->and(($this->state)($due))->toBe(['partial', 100, 0, 9900]);
});

it('answers a repeated key as the first time, also when the account was hidden meanwhile', function () {
    $member = Tenants::member($this->workspace);
    $due = ($this->make)(10000, [], $member);
    $send = fn (string $key) => ($this->client)($member)->postJson("/api/v1/dues/{$due}/settle", ['account_id' => $this->account->id, 'amount' => money(100)], ['Idempotency-Key' => $key]);
    $first = $send('one')->assertCreated();
    ($this->client)()->patchJson("/api/v1/accounts/{$this->account->id}", ['visibility' => 'private'])->assertOk();

    // What they were told then, word for word, and nothing that was changed since.
    ($this->client)()->patchJson("/api/v1/transactions/{$first->json('data.payments.0.transaction_id')}", ['occurred_on' => '2026-03-01', 'description' => 'Secret'])->assertOk();
    expect($send('one')->assertCreated()->assertContract()->assertHeader('Idempotency-Replayed', 'true')->json())->toBe($first->json());
    $send('two')->assertValidationFailed(['account_id']);
    expect(($this->rows)())->toBe([1, 1])->and(($this->state)($due))->toBe(['partial', 100, 0, 9900]);
});

it('does not ask the database for every due of a list, or every payment of a due', function () {
    $queries = function (Closure $request): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();

        return count(DB::getQueryLog());
    };
    $due = ($this->make)();
    ($this->pay)($due, ['amount' => money(1)]);
    $list = fn () => ($this->client)()->getJson('/api/v1/dues')->assertOk();
    $one = fn () => ($this->client)()->getJson("/api/v1/dues/{$due}")->assertOk();
    $list();
    $one();
    [$inList, $inOne] = [$queries($list), $queries($one)];
    foreach (range(1, 4) as $n) {
        ($this->pay)($due, ['amount' => money(1), 'status' => 'draft'])->assertCreated();
        ($this->pay)(($this->make)(), ['amount' => money(1)])->assertCreated();
    }
    expect($queries($list))->toBe($inList)->and($queries($one))->toBe($inOne);
});

it('gives a payment the category of its kind when nobody chose one', function () {
    app(SystemCategories::class)->define(new SystemCategory('test_given_back', 'income', 'categories::defaults.taxes', 'receipt', '#525E76', isCounted: false));
    app(PaymentCategories::class)->register(Due::MILESTONE, Due::RECEIVABLE, 'test_given_back');
    $make = fn (string $kind = Due::MILESTONE): string => Tenants::within($this->workspace, fn () => app(CreateModuleDue::class)->handle($kind, $this->contact, $this->contact->id, Due::RECEIVABLE, 'x', Money::of(1000, 'EGP')), as: $this->owner)->id;
    $category = fn (string $transactionId) => Tenants::within($this->workspace, fn () => stored($this->workspace, $transactionId)->lines->sole()->category?->system_key);
    $paid = fn (string $due, array $data = []) => $category(($this->pay)($due, $data)->assertCreated()->json('data.payments.0.transaction_id'));
    $own = categoryOf($this->workspace, 'Odds', 'income');

    expect($paid($make()))->toBe('test_given_back')
        ->and($paid($make(), ['category_id' => null]))->toBe('test_given_back')
        ->and($paid($make(), ['category_id' => $own->id]))->toBeNull()
        ->and($paid($make(Due::INVOICE)))->toBeNull();

    // One that is there gets it when all of it is the payment, and keeps what somebody chose.
    $linked = function (int $amount, array $lines = []) use ($make, $category): ?string {
        $transaction = Transactions::income($this->workspace, $this->account, $amount, $lines === [] ? [] : ['lines' => $lines]);
        ($this->link)($make(), $transaction->id, 1000)->assertCreated();

        return $category($transaction->id);
    };
    expect($linked(1000))->toBe('test_given_back')->and($linked(1500))->toBeNull()->and($linked(1000, [['category_id' => $own->id]]))->toBeNull();
});

it('takes back the category that linking gave, and only that', function () {
    app(SystemCategories::class)->define(new SystemCategory('test_given_back', 'income', 'categories::defaults.taxes', 'receipt', '#525E76', isCounted: false));
    app(PaymentCategories::class)->register(Due::MILESTONE, Due::RECEIVABLE, 'test_given_back');
    $make = fn (): string => Tenants::within($this->workspace, fn () => app(CreateModuleDue::class)->handle(Due::MILESTONE, $this->contact, $this->contact->id, Due::RECEIVABLE, 'x', Money::of(1000, 'EGP')), as: $this->owner)->id;
    $of = fn (string $transactionId) => Tenants::within($this->workspace, fn () => stored($this->workspace, $transactionId)->lines->sole()->category?->only(['id', 'system_key']));
    $off = fn (string $due, string $payment, $user = null) => ($this->client)($user)->deleteJson("/api/v1/dues/{$due}/payments/{$payment}")->assertNoContent();
    $given = $of(($this->pay)($recorded = $make())->json('data.payments.0.transaction_id'));
    expect($given['system_key'])->toBe('test_given_back');

    // Given by the link, on one that counts and on a draft.
    foreach (['posted', 'draft'] as $status) {
        $transaction = Transactions::income($this->workspace, $this->account, 1000, ['status' => $status]);
        $payment = ($this->link)($due = $make(), $transaction->id, 1000)->assertCreated()->json('meta.payment_id');
        expect($of($transaction->id))->toBe($given);
        $off($due, $payment);
        expect($of($transaction->id))->toBeNull()->and(($this->state)($due))->toBe(['open', 0, 0, 1000]);
    }

    // Not what somebody chose: before the link, after it, or with the payment that was recorded.
    $own = categoryOf($this->workspace, 'Odds', 'income');
    $chosen = Transactions::income($this->workspace, $this->account, 1000, ['lines' => [['category_id' => $given['id']]]]);
    $payment = ($this->link)($due = $make(), $chosen->id, 1000)->json('meta.payment_id');
    $off($due, $payment);
    expect($of($chosen->id))->toBe($given);
    $later = Transactions::income($this->workspace, $this->account, 1000);
    $payment = ($this->link)($due = $make(), $later->id, 1000)->json('meta.payment_id');
    ($this->client)()->patchJson("/api/v1/transactions/{$later->id}", ['lines' => [['category_id' => $own->id]]])->assertOk();
    $off($due, $payment);
    expect($of($later->id)['id'])->toBe($own->id);
    $payment = ($this->show)($recorded)->json('data.payments.0');
    $off($recorded, $payment['id']);
    expect($of($payment['transaction_id']))->toBe($given);

    // A void one stays as it was, and so does one the acting member does not see.
    $void = Transactions::income($this->workspace, $this->account, 1000);
    $payment = ($this->link)($due = $make(), $void->id, 1000)->json('meta.payment_id');
    ($this->void)($void->id)->assertOk();
    $off($due, $payment);
    expect($of($void->id))->toBe($given);
    $member = Tenants::member($this->workspace, 'admin');
    $hidden = Transactions::income($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], 0, $member), 1000, as: $member);
    $payment = ($this->link)($due = $make(), $hidden->id, 1000, user: $member)->assertCreated()->json('meta.payment_id');
    $off($due, $payment);
    expect($of($hidden->id))->toBe($given);
});
