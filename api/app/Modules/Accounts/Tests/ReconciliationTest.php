<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Models\Reconciliation;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\PostTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

beforeEach(function () {
    // Half past midnight of the 16th in Cairo.
    Carbon::setTestNow('2026-03-15 22:30:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'locale' => 'en']);
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, ['opening_on' => '2026-03-01'], 10000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->reconcile = fn (Account $account, int $real, int $app, array $data = [], $user = null) => ($this->client)($user)->postJson("/api/v1/accounts/{$account->id}/reconcile", [
        'statement_balance' => money($real, $account->currency), 'app_balance' => money($app, $account->currency), ...$data,
    ]);
    $this->history = fn (Account $account, $user = null) => ($this->client)($user)->getJson("/api/v1/accounts/{$account->id}/reconciliations");
    $this->count = fn (): int => Tenants::within($this->workspace, fn () => Reconciliation::query()->count() + Transaction::query()->count());
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('records the difference as an adjustment', function (int $real, string $type, int $amount, string $kind) {
    $category = categoryOf($this->workspace, 'Odds', $kind);
    $answer = ($this->reconcile)($this->account, $real, 10000, ['statement_on' => '2026-03-10', 'note' => 'From the app of the bank', 'category_id' => strtoupper($category->id)])
        ->assertCreated()->assertContract();
    $transaction = stored($this->workspace, $answer->json('data.adjustment.transaction_id'));

    expect($answer->json('data'))->toBe([
        'id' => $answer->json('data.id'), 'statement_on' => '2026-03-10', 'statement_balance' => money($real), 'app_balance' => money(10000), 'difference' => money($real - 10000),
        'note' => 'From the app of the bank', 'adjustment' => ['transaction_id' => $transaction->id, 'status' => 'posted'],
        'created_by' => ['id' => $this->owner->id, 'name' => $this->owner->name], 'created_at' => '2026-03-15T22:30:00Z',
    ])->and($transaction->only(['type', 'status', 'account_id', 'occurred_on', 'description', 'source', 'source_ref']))->toBe([
        'type' => $type, 'status' => 'posted', 'account_id' => $this->account->id, 'occurred_on' => '2026-03-10', 'description' => 'Balance correction',
        'source' => 'manual', 'source_ref' => 'reconciliation:'.$answer->json('data.id'),
    ])->and($transaction->amount->amount)->toBe($amount)->and($transaction->lines->sole()->category_id)->toBe($category->id)
        ->and(balanceOf($this->account))->toBe($real);
    ($this->history)($this->account)->assertOk()->assertContract()->assertJsonPath('data', [$answer->json('data')]);
})->with([
    'more than the app knows' => [12500, 'income', 2500, 'income'],
    'less' => [9000, 'expense', 1000, 'expense'],
    'below zero' => [-1, 'expense', 10001, 'expense'],
]);

it('records only the comparison when there is no difference', function () {
    ($this->reconcile)($this->account, 10000, 10000, ['category_id' => '01jabcdefghjkmnpqrstvwxyz0', 'note' => null])->assertCreated()->assertContract()
        ->assertJsonPath('data.difference.amount', 0)->assertJsonPath('data.adjustment', null)->assertJsonPath('data.statement_on', '2026-03-16')->assertJsonPath('data.note', null);
    expect(($this->count)())->toBe(1)->and(balanceOf($this->account))->toBe(10000);
});

it('compares what is owed on a card as a negative number', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card', 'opening_on' => '2026-03-01'], -30000);
    ($this->reconcile)($card, -35000, -30000)->assertCreated()->assertJsonPath('data.difference.amount', -5000);
    expect(balanceOf($card))->toBe(-35000);
    // More was paid than was owed.
    ($this->reconcile)($card, 100, -35000)->assertCreated()->assertJsonPath('data.difference.amount', 35100);
    expect(balanceOf($card))->toBe(100);
});

it('knows the balance at the end of a day', function () {
    foreach ([['2026-02-20', 'income', 5], ['2026-03-05', 'expense', 100], ['2026-03-05', 'income', 30], ['2026-03-06', 'expense', 1000]] as [$day, $type, $amount]) {
        Transactions::{$type}($this->workspace, $this->account, $amount, ['occurred_on' => $day]);
    }
    Transactions::expense($this->workspace, $this->account, 7, ['status' => 'pending', 'occurred_on' => '2026-03-02']);
    $gone = Transactions::expense($this->workspace, $this->account, 9, ['occurred_on' => '2026-03-02']);
    ($this->client)()->postJson("/api/v1/transactions/{$gone->id}/void", ['reason' => 'x'])->assertOk();
    $on = fn (?string $day) => ($this->client)()->getJson("/api/v1/accounts/{$this->account->id}/balance".($day === null ? '' : "?on={$day}"));

    // What was recorded for a day before the opening balance is in the balance, too.
    foreach (['2026-03-01' => 10005, '2026-03-04' => 10005, '2026-03-05' => 9935, '2026-03-06' => 8935] as $day => $balance) {
        $on($day)->assertOk()->assertContract()->assertExactJson(['data' => ['on' => $day, 'balance' => money($balance), 'waiting_adjustment' => null]]);
    }
    $on(null)->assertOk()->assertJsonPath('data', ['on' => '2026-03-16', 'balance' => money(8935), 'waiting_adjustment' => null]);
    foreach (['2026-03-17', '2026-02-28', '2026-3-1', 'x', '9999-12-31'] as $day) {
        $on($day)->assertValidationFailed(['on'])->assertContract();
    }

    // The statement is of the 5th: what was spent on the 6th is not missing from it.
    ($this->reconcile)($this->account, 9900, 9935, ['statement_on' => '2026-03-05'])->assertCreated()->assertJsonPath('data.difference.amount', -35);
    expect(balanceOf($this->account))->toBe(8900);
    $on('2026-03-05')->assertJsonPath('data.balance.amount', 9900);
    $on('2026-03-04')->assertJsonPath('data.balance.amount', 10005);
});

it('says so when the balance is not what the person saw, and records nothing', function () {
    Transactions::expense($this->workspace, $this->account, 300);
    $before = ($this->count)();
    ($this->reconcile)($this->account, 9000, 10000)->assertApiError(409, 'balance_changed')->assertContract()->assertJsonPath('error.details.app_balance', money(9700));
    expect(($this->count)())->toBe($before)->and(balanceOf($this->account))->toBe(9700);
    // Not a balance the day before.
    ($this->reconcile)($this->account, 9000, 10000, ['statement_on' => '2026-03-14'])->assertCreated();
});

it('refuses bad input and records nothing', function (array $data, string $field) {
    ($this->reconcile)($this->account, 9000, 10000, $data)->assertValidationFailed([$field])->assertContract();
    expect(($this->count)())->toBe(0);
})->with([
    'no balance' => [['statement_balance' => null], 'statement_balance'],
    'a float' => [['statement_balance' => ['amount' => 1.5, 'currency' => 'EGP']], 'statement_balance'],
    'another currency' => [['statement_balance' => ['amount' => 1, 'currency' => 'USD']], 'statement_balance'],
    'too much' => [['statement_balance' => ['amount' => 9_007_199_254_740_992, 'currency' => 'EGP']], 'statement_balance'],
    'too large a difference' => [['statement_balance' => ['amount' => 1_000_000_000_010_000, 'currency' => 'EGP']], 'statement_balance'],
    'nothing seen' => [['app_balance' => null], 'app_balance'],
    'seen in another currency' => [['app_balance' => ['amount' => 10000, 'currency' => 'USD']], 'app_balance'],
    'tomorrow' => [['statement_on' => '2026-03-17'], 'statement_on'],
    'before the opening balance' => [['statement_on' => '2026-02-28'], 'statement_on'],
    'no day' => [['statement_on' => '2026-02-30'], 'statement_on'],
    'a long note' => [['note' => str_repeat('n', 501)], 'note'],
    'a note with a line break' => [['note' => "a\nb"], 'note'],
    'no such category' => [['category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
    'half a rate' => [['fx_typed' => ['rate' => '1']], 'fx_typed'],
    'a rate for the base currency' => [['fx_typed' => ['rate' => '2', 'per' => 'EGP']], 'fx_typed'],
]);

it('takes a category of the kind the difference has, of this workspace', function () {
    $income = categoryOf($this->workspace, 'Gifts', 'income');
    $theirs = categoryOf(Tenants::workspace());
    foreach ([$income->id, $theirs->id] as $id) {
        ($this->reconcile)($this->account, 9000, 10000, ['category_id' => $id])->assertValidationFailed(['category_id'])->assertContract();
    }
    ($this->reconcile)($this->account, 11000, 10000, ['category_id' => $income->id])->assertCreated();
});

it('needs a rate for an account in another currency, and takes one', function () {
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD', 'opening_on' => '2026-03-01'], 500);
    ($this->reconcile)($dollars, 700, 500)->assertApiError(422, 'exchange_rate_missing')->assertContract();
    // Nothing is converted when nothing is recorded.
    ($this->reconcile)($dollars, 500, 500)->assertCreated();
    $id = ($this->reconcile)($dollars, 700, 500, ['fx_typed' => ['rate' => '50', 'per' => 'USD']])->assertCreated()->assertContract()->json('data.adjustment.transaction_id');
    expect(stored($this->workspace, $id)->base_amount)->toBe(10000);
    Rates::feed('2026-03-01', ['EGP' => '40']);
    $id = ($this->reconcile)($dollars, 600, 700)->assertCreated()->json('data.adjustment.transaction_id');
    expect(stored($this->workspace, $id)->base_amount)->toBe(4000);
});

it('writes the description in the language of the workspace, whoever reconciles', function () {
    $workspace = Tenants::workspace($this->owner, ['base_currency' => 'EGP', 'locale' => 'ar']);
    $account = Accounts::make($workspace);
    $id = Tenants::as($this, $this->owner, $workspace)->postJson("/api/v1/accounts/{$account->id}/reconcile", ['statement_balance' => money(5), 'app_balance' => money(0)], ['Accept-Language' => 'en'])->assertCreated()->json('data.adjustment.transaction_id');
    expect(stored($workspace, $id)->description)->toBe('تصحيح الرصيد');
});

it('waits when a rule holds the adjustment back', function () {
    $rule = new class implements PostingRule
    {
        /** @var list<string> */
        public array $asked = [];

        public function holdsBack(Transaction $transaction): bool
        {
            return true;
        }

        public function heldBack(Transaction $transaction): void
        {
            $this->asked[] = $transaction->id;
        }
    };
    app()->instance($rule::class, $rule);
    app(PostingRules::class)->register('approvals', $rule::class);
    $id = ($this->reconcile)($this->account, 9000, 10000)->assertCreated()->assertContract()->assertJsonPath('data.adjustment.status', 'pending')->json('data.adjustment.transaction_id');
    expect($rule->asked)->toBe([$id])->and(balanceOf($this->account))->toBe(10000);

    // The difference is recorded already: a second one would count twice once both are let through.
    $waiting = fn (Account $account, string $query = '') => ($this->client)()->getJson("/api/v1/accounts/{$account->id}/balance{$query}")->assertOk()->assertContract()->json('data.waiting_adjustment');
    expect($waiting($this->account, '?on=2026-03-05'))->toBe(['transaction_id' => $id, 'status' => 'pending', 'statement_on' => '2026-03-16', 'difference' => money(-1000)]);
    foreach ([[9000, []], [10000, []], [9000, ['statement_on' => '2026-03-05']]] as [$real, $data]) {
        ($this->reconcile)($this->account, $real, 10000, $data)->assertApiError(409, 'adjustment_pending')->assertContract()->assertJsonPath('error.details.transaction_id', $id);
    }
    expect(($this->count)())->toBe(2)->and($waiting($other = Accounts::make($this->workspace)))->toBeNull();
    ($this->reconcile)($other, 0, 0)->assertCreated();

    // Until it is let through, or voided.
    Tenants::within($this->workspace, fn () => app(PostTransaction::class)->handle(Transaction::query()->findOrFail($id), by: 'approvals'), as: $this->owner);
    expect(balanceOf($this->account))->toBe(9000)->and($waiting($this->account))->toBeNull();
    $id = ($this->reconcile)($this->account, 9500, 9000)->assertCreated()->json('data.adjustment.transaction_id');
    ($this->client)()->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertOk();
    expect($waiting($this->account))->toBeNull();
    ($this->reconcile)($this->account, 9500, 9000)->assertCreated();
});

it('keeps the adjustment as it is, except for its words, and shows that it was voided', function () {
    $id = ($this->reconcile)($this->account, 9000, 10000)->assertCreated()->json('data.adjustment.transaction_id');
    $url = "/api/v1/transactions/{$id}";
    ($this->client)()->getJson($url)->assertOk()->assertContract()->assertJsonPath('data.in_use_by', ['module' => 'accounts', 'message' => __('accounts::errors.adjustment_stays')])
        ->assertJsonPath('data.can.update', true)->assertJsonPath('data.can.void', true);
    $other = Accounts::make($this->workspace);
    foreach ([['amount' => money(1)], ['type' => 'income'], ['occurred_on' => '2026-03-02'], ['account_id' => $other->id]] as $change) {
        ($this->client)()->patchJson($url, $change)->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'accounts');
    }
    ($this->client)()->patchJson($url, ['description' => 'Lost on the way', 'lines' => [['category_id' => categoryOf($this->workspace)->id]], 'tag_ids' => [tagOf($this->workspace, 't')->id]])->assertOk();

    ($this->client)()->postJson("{$url}/void", ['reason' => 'Found it'])->assertOk();
    expect(balanceOf($this->account))->toBe(10000);
    ($this->history)($this->account)->assertOk()->assertContract()->assertJsonPath('data.0.adjustment', ['transaction_id' => $id, 'status' => 'void']);
});

it('lists the last one first, page by page', function () {
    $ids = array_map(fn (int $n) => ($this->reconcile)($this->account, 10000 + $n, 9999 + $n)->json('data.id'), [1, 2, 3]);
    $page = fn (string $query) => ($this->client)()->getJson("/api/v1/accounts/{$this->account->id}/reconciliations?{$query}");
    $first = $page('limit=2')->assertOk()->assertContract();
    expect($first->json('data.*.id'))->toBe([$ids[2], $ids[1]])
        ->and($page('limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk()->json('data.*.id'))->toBe([$ids[0]]);
    foreach (['cursor=x', 'cursor='.base64_encode('{"id":null,"_pointsToNextItems":true}'), 'cursor='.base64_encode('{"name":"x","_pointsToNextItems":true}'), 'limit=101'] as $query) {
        $page($query)->assertStatus(422)->assertContract();
    }
    ($this->reconcile)(Accounts::make($this->workspace), 1, 0)->assertCreated();
    expect($page('')->json('data'))->toHaveCount(3);
});

it('refuses an archived account, whose history stays', function () {
    ($this->reconcile)($this->account, 9000, 10000)->assertCreated();
    ($this->client)()->postJson("/api/v1/accounts/{$this->account->id}/archive")->assertOk()->assertJsonPath('data.can.reconcile', false);
    ($this->reconcile)($this->account, 1, 9000)->assertApiError(409, 'account_is_archived')->assertContract();
    ($this->history)($this->account)->assertOk()->assertJsonCount(1, 'data');
    ($this->client)()->getJson("/api/v1/accounts/{$this->account->id}/balance")->assertOk();
});

it('keeps an account that was only ever compared', function () {
    ($this->reconcile)($this->account, 10000, 10000)->assertCreated();
    ($this->client)()->deleteJson("/api/v1/accounts/{$this->account->id}")->assertApiError(409, 'account_in_use')->assertContract();
    ($this->client)()->patchJson("/api/v1/accounts/{$this->account->id}", ['currency' => 'USD', 'opening_balance' => money(1, 'USD')])->assertApiError(409, 'account_in_use');
});

it('needs to see the account and to record transactions', function () {
    $viewer = Tenants::member($this->workspace, 'viewer');
    ($this->reconcile)($this->account, 9000, 10000, [], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->getJson("/api/v1/accounts/{$this->account->id}")->assertJsonPath('data.can.reconcile', false);
    ($this->history)($this->account, $viewer)->assertOk();
    ($this->client)($viewer)->getJson("/api/v1/accounts/{$this->account->id}/balance")->assertOk();

    // Nothing of the account changes, so it need not be theirs to change.
    $member = Tenants::member($this->workspace);
    ($this->client)($member)->getJson("/api/v1/accounts/{$this->account->id}")->assertJsonPath('data.can.reconcile', true)->assertJsonPath('data.can.update', false);
    ($this->reconcile)($this->account, 9000, 10000, [], $member)->assertCreated()->assertJsonPath('data.created_by.id', $member->id);

    $recorder = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Recorder', ['transactions.view', 'transactions.create']));
    ($this->reconcile)($this->account, 1, 9000, [], $recorder)->assertApiError(403, 'forbidden');
    ($this->history)($this->account, $recorder)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($recorder)->getJson("/api/v1/accounts/{$this->account->id}/balance")->assertApiError(403, 'forbidden')->assertContract();
});

it('does not exist in another workspace', function () {
    ($this->reconcile)($this->account, 9000, 10000)->assertCreated();
    $other = Tenants::workspace();
    $client = fn () => Tenants::as($this, $other->owner, $other);
    $client()->getJson("/api/v1/accounts/{$this->account->id}/reconciliations")->assertApiError(404, 'not_found')->assertContract();
    $client()->getJson("/api/v1/accounts/{$this->account->id}/balance")->assertApiError(404, 'not_found')->assertContract();
    $client()->postJson("/api/v1/accounts/{$this->account->id}/reconcile", ['statement_balance' => money(1), 'app_balance' => money(9000)])->assertApiError(404, 'not_found')->assertContract();
    expect(balanceOf($this->account))->toBe(9000);
});

it('goes where the account goes when it is hidden and shared', function () {
    $member = Tenants::member($this->workspace);
    $account = Accounts::make($this->workspace, ['name' => 'Safe', 'visibility' => 'private'], 500, as: $member);
    $secret = ($this->reconcile)($account, 400, 500, ['note' => 'Bought a present'], $member)->assertCreated()->json('data');
    foreach (everybodyElse($this->workspace) as $who => $user) {
        ($this->history)($account, $user)->assertApiError(404, 'not_found');
        ($this->reconcile)($account, 1, 400, [], $user)->assertApiError(404, 'not_found');
        ($this->client)($user)->getJson("/api/v1/accounts/{$account->id}/balance")->assertApiError(404, 'not_found');
        expect(Tenants::within($this->workspace, fn () => ActivityLog::query()->visibleTo($user->id)->where('subject_id', $account->id)->count()))->toBe(0, $who);
    }
    expect(logOf($this->workspace, $account->id)->last()->only(['action', 'private_to']))->toBe(['action' => 'account.reconciled', 'private_to' => $member->id]);

    ($this->client)($member)->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => 'workspace'])->assertOk();
    ($this->history)($account)->assertOk()->assertContract()->assertJsonPath('data', [$secret]);
    // What was written down while it was private stays the owner's.
    expect(Tenants::within($this->workspace, fn () => ActivityLog::query()->visibleTo($this->owner->id)->where('action', 'account.reconciled')->count()))->toBe(0);
    ($this->reconcile)($account, 300, 400)->assertCreated();

    ($this->client)($member)->patchJson("/api/v1/accounts/{$account->id}", ['visibility' => 'private'])->assertOk();
    ($this->history)($account)->assertApiError(404, 'not_found');
    ($this->history)($account, $member)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.created_by.id', $this->owner->id);
});

it('writes the comparison in the activity log, without the note', function () {
    $id = ($this->reconcile)($this->account, 9000, 10000, ['note' => 'Secret'])->json('data.id');
    $entry = logOf($this->workspace, $this->account->id)->last();
    expect($entry->action)->toBe('account.reconciled')->and($entry->user_id)->toBe($this->owner->id)->and($entry->private_to)->toBeNull()->and($entry->changes)->toEqual([
        'reconciliation_id' => $id, 'statement_on' => '2026-03-16', 'statement_balance_amount' => 9000, 'app_balance_amount' => 10000, 'difference_amount' => -1000, 'currency' => 'EGP',
    ]);
});

it('does it once for one key', function () {
    $send = fn (int $real) => ($this->client)()->postJson("/api/v1/accounts/{$this->account->id}/reconcile", ['statement_balance' => money($real), 'app_balance' => money(10000)], ['Idempotency-Key' => 'one']);
    $first = $send(9000)->assertCreated();
    expect($send(9000)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->json())->toBe($first->json());
    $send(8000)->assertApiError(422, 'idempotency_key_reused')->assertContract();
    expect(balanceOf($this->account))->toBe(9000)->and(($this->count)())->toBe(2);
});

it('answers a repeated key as the first time, also when the account was hidden meanwhile', function () {
    $member = Tenants::member($this->workspace);
    $send = fn (string $key) => ($this->client)($member)->postJson("/api/v1/accounts/{$this->account->id}/reconcile", ['statement_balance' => money(9000), 'app_balance' => money(10000)], ['Idempotency-Key' => $key]);
    $first = $send('one')->assertCreated();
    ($this->client)()->patchJson("/api/v1/accounts/{$this->account->id}", ['visibility' => 'private'])->assertOk();

    // What they were told then, word for word.
    expect($send('one')->assertCreated()->assertContract()->assertHeader('Idempotency-Replayed', 'true')->json())->toBe($first->json());
    $send('two')->assertApiError(404, 'not_found');
    expect(balanceOf($this->account))->toBe(9000)->and(($this->count)())->toBe(2);
});
