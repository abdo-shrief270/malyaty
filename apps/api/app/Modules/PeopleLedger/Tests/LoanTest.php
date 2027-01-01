<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'locale' => 'ar']);
    Features::enable($this->workspace, 'people_ledger');
    $this->owner = $this->workspace->owner;
    $this->karim = contactOf($this->workspace, 'Karim');
    $this->account = Accounts::make($this->workspace, [], 1000000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->lend = fn (array $data = [], $user = null) => ($this->client)($user)->postJson('/api/v1/loans', [
        'direction' => 'lent', 'contact_id' => $this->karim->id, 'amount' => money(500000), 'account_id' => $this->account->id, ...$data,
    ]);
    $this->cancel = fn (string $id, array $data = [], $user = null) => ($this->client)($user)->postJson("/api/v1/loans/{$id}/cancel", $data);
    $this->counts = fn (): array => Tenants::within($this->workspace, fn () => [Due::query()->count(), Transaction::query()->count()]);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
});

it('records what was lent or borrowed, with the money that moved', function (string $direction, string $due, string $type, int $balance, string $key, string $title) {
    $tag = tagOf($this->workspace, 'family');
    $answer = ($this->lend)(['direction' => $direction, 'contact_id' => strtoupper($this->karim->id), 'due_on' => '2026-06-01', 'notes' => 'For the car', 'occurred_on' => '2026-03-01', 'tag_ids' => [$tag->id]])
        ->assertCreated()->assertContract()
        ->assertJsonPath('data.direction', $direction)->assertJsonPath('data.due.direction', $due)->assertJsonPath('data.due.kind', 'loan')
        ->assertJsonPath('data.due.title', $title)->assertJsonPath('data.due.notes', 'For the car')->assertJsonPath('data.due.origin', null)
        ->assertJsonPath('data.due.due_on', '2026-06-01')->assertJsonPath('data.due.status', 'open')->assertJsonPath('data.can.cancel', true);
    $id = $answer->json('data.id');
    $transaction = moneyOf($this->workspace, $id);

    expect($answer->json('data.due.id'))->toBe($id)
        ->and($answer->json('data.transaction'))->toBe([
            'is_hidden' => false, 'transaction_id' => $transaction->id, 'account' => ['id' => $this->account->id, 'name' => $this->account->name, 'type' => $this->account->type],
            'amount' => money(500000), 'occurred_on' => '2026-03-01', 'status' => 'posted',
        ])
        ->and($transaction->only(['type', 'status', 'contact_id', 'description', 'source']))->toBe(['type' => $type, 'status' => 'posted', 'contact_id' => $this->karim->id, 'description' => $title, 'source' => 'manual'])
        ->and($transaction->lines->sole()->category->system_key)->toBe($key)->and($transaction->tags->pluck('id')->all())->toBe([$tag->id])
        ->and(balanceOf($this->account))->toBe($balance);
    ($this->client)()->getJson("/api/v1/loans/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $answer->json('data'));
})->with([
    'lent' => ['lent', 'receivable', 'expense', 500000, 'loan_lent', 'مبلغ أقرضته'],
    'borrowed' => ['borrowed', 'payable', 'income', 1500000, 'loan_borrowed', 'مبلغ اقترضته'],
]);

it('notes a loan from before the app without moving any money', function () {
    $id = ($this->lend)(['account_id' => null, 'amount' => money(7000, 'USD'), 'title' => 'Old loan'])->assertCreated()->assertContract()
        ->assertJsonPath('data.transaction', null)->assertJsonPath('data.due.title', 'Old loan')->assertJsonPath('data.due.amount', money(7000, 'USD'))->json('data.id');
    expect(($this->counts)())->toBe([1, 0])->and(balanceOf($this->account))->toBe(1000000);
    ($this->cancel)($id)->assertOk()->assertContract()->assertJsonPath('data.due.status', 'cancelled')->assertJsonPath('data.can.cancel', false);
});

it('is no income and no spending, and neither is what comes back', function () {
    $loan = ($this->lend)()->json('data.id');
    ($this->lend)(['direction' => 'borrowed', 'amount' => money(80000)]);
    ($this->client)()->postJson("/api/v1/dues/{$loan}/settle", ['account_id' => $this->account->id, 'amount' => money(200000)])->assertCreated()->assertContract();
    $debt = Tenants::within($this->workspace, fn () => Due::query()->where('direction', 'payable')->sole()->id);
    ($this->client)()->postJson("/api/v1/dues/{$debt}/settle", ['account_id' => $this->account->id, 'amount' => money(30000)])->assertCreated();
    // Whoever names another category wants it to count.
    ($this->lend)(['amount' => money(100), 'category_id' => categoryOf($this->workspace)->id])->assertCreated();

    $report = fn (string $name) => ($this->client)()->getJson("/api/v1/reports/{$name}?from=2026-03-01&to=2026-03-31")->assertOk()->json('data');
    expect($report('trend')['totals'])->toBe(['income' => money(0), 'expense' => money(100), 'net' => money(-100)])
        ->and(array_map(fn (array $money) => $money['amount'], $report('cash-flow')['totals']))
        ->toBe(['start_balance' => 0, 'opening_balances' => 1000000, 'income' => 0, 'expense' => 100, 'loans_in' => 280000, 'loans_out' => 530000, 'moved_in' => 0, 'moved_out' => 0, 'rate_difference' => 0, 'end_balance' => 749900]);
    $names = Tenants::within($this->workspace, fn () => Transaction::query()->with('lines.category')->orderBy('id')->get()->map(fn (Transaction $row) => $row->lines->sole()->category->system_key)->all());
    expect($names)->toBe(['loan_lent', 'loan_borrowed', 'loan_paid_back_to_me', 'loan_paid_back_by_me', null]);
});

it('refuses bad input and records nothing', function (array $data, string $field) {
    ($this->lend)($data)->assertValidationFailed([$field])->assertContract();
    expect(($this->counts)())->toBe([0, 0]);
})->with([
    'no direction' => [['direction' => 'given'], 'direction'],
    'an unknown contact' => [['contact_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'contact_id'],
    'nothing' => [['amount' => money(0)], 'amount'],
    'a fraction' => [['amount' => ['amount' => 1.5, 'currency' => 'EGP']], 'amount'],
    'another currency than the account' => [['amount' => money(1, 'USD')], 'amount'],
    'an unknown account' => [['account_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'account_id'],
    'a day to come' => [['occurred_on' => '2026-03-16'], 'occurred_on'],
    'a day that is none' => [['due_on' => '2026-02-30'], 'due_on'],
    'a title that is too long' => [['title' => str_repeat('a', 151)], 'title'],
    'a category without a transaction' => [['account_id' => null, 'category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
    'a day without a transaction' => [['account_id' => null, 'occurred_on' => '2026-03-01'], 'occurred_on'],
    'an unknown category' => [['category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
]);

it('takes no archived contact and no category of the other kind', function () {
    $gone = contactOf($this->workspace, 'Gone', ['is_archived' => true]);
    ($this->lend)(['contact_id' => $gone->id])->assertValidationFailed(['contact_id']);
    ($this->lend)(['contact_id' => $gone->id, 'account_id' => null])->assertValidationFailed(['contact_id']);
    ($this->lend)(['category_id' => categoryOf($this->workspace, 'Pay', 'income')->id])->assertValidationFailed(['category_id'])->assertContract();
    expect(($this->counts)())->toBe([0, 0]);
});

it('lends in the currency of the account', function () {
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD'], 100000);
    $data = ['account_id' => $dollars->id, 'amount' => money(1000, 'USD')];
    ($this->lend)($data)->assertApiError(422, 'exchange_rate_missing')->assertContract();
    expect(($this->counts)())->toBe([0, 0]);
    ($this->lend)([...$data, 'fx_typed' => ['rate' => '50', 'per' => 'USD']])->assertCreated()->assertJsonPath('data.due.amount', money(1000, 'USD'));
    Rates::feed('2026-03-15', ['EGP' => '52']);
    $id = ($this->lend)($data)->assertCreated()->json('data.id');
    expect(moneyOf($this->workspace, $id)->base_amount)->toBe(52000);
});

it('records nothing when a rule of the workspace holds the money back', function () {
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

    ($this->lend)()->assertApiError(409, 'loan_needs_approval')->assertContract();
    expect(($this->counts)())->toBe([0, 0])->and(balanceOf($this->account))->toBe(1000000);
});

it('records once for one key', function () {
    $headers = ['Idempotency-Key' => 'lend-1'];
    $send = fn () => ($this->client)()->postJson('/api/v1/loans', ['direction' => 'lent', 'contact_id' => $this->karim->id, 'amount' => money(100), 'account_id' => $this->account->id], $headers);
    $first = $send()->assertCreated();
    expect($send()->assertCreated()->json('data.id'))->toBe($first->json('data.id'))->and(($this->counts)())->toBe([1, 1]);
});

it('cancels a loan with its transaction', function () {
    $id = ($this->lend)()->json('data.id');
    ($this->cancel)($id, ['reason' => 'Never happened'])->assertOk()->assertContract()
        ->assertJsonPath('data.due.status', 'cancelled')->assertJsonPath('data.transaction.status', 'void')->assertJsonPath('data.can.cancel', false);
    expect(balanceOf($this->account))->toBe(1000000)->and(moneyOf($this->workspace, $id)->void_reason)->toBe('Never happened');
    // Once more changes nothing.
    ($this->cancel)($id)->assertOk()->assertJsonPath('data.due.status', 'cancelled');
    ($this->cancel)($id, ['reason' => str_repeat('a', 501)])->assertValidationFailed(['reason']);
});

it('is not cancelled while something is paid back', function (string $status) {
    $id = ($this->lend)()->json('data.id');
    $payment = ($this->client)()->postJson("/api/v1/dues/{$id}/settle", ['account_id' => $this->account->id, 'amount' => money(1), 'status' => $status])->assertCreated()->json('meta.payment_id');
    ($this->client)()->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.can.cancel', false);
    ($this->cancel)($id)->assertApiError(409, 'due_has_payments')->assertContract();
    expect(moneyOf($this->workspace, $id)->status)->toBe('posted');
    ($this->client)()->deleteJson("/api/v1/dues/{$id}/payments/{$payment}")->assertNoContent();
    ($this->cancel)($id)->assertOk();
})->with(['posted', 'draft']);

it('takes the money back when only the due was cancelled', function () {
    $id = ($this->lend)()->json('data.id');
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => true])->assertOk();
    expect(balanceOf($this->account))->toBe(500000);
    ($this->client)()->getJson("/api/v1/loans/{$id}")->assertJsonPath('data.can.cancel', true);
    ($this->cancel)($id)->assertOk()->assertJsonPath('data.transaction.status', 'void');
    expect(balanceOf($this->account))->toBe(1000000);
});

it('keeps the loan and its transaction saying the same', function () {
    $id = ($this->lend)()->json('data.id');
    $transaction = moneyOf($this->workspace, $id)->id;
    $url = "/api/v1/transactions/{$transaction}";
    $sara = contactOf($this->workspace, 'Sara');
    $other = Accounts::make($this->workspace);

    foreach ([['amount' => money(1)], ['account_id' => $other->id], ['contact_id' => $sara->id], ['contact_id' => null], ['type' => 'income', 'lines' => [['category_id' => null]]]] as $change) {
        ($this->client)()->patchJson($url, $change)->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'people_ledger');
    }
    ($this->client)()->postJson("{$url}/void", ['reason' => 'x'])->assertApiError(409, 'transaction_in_use');
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$transaction], 'action' => 'void', 'reason' => 'x'])->assertApiError(422, 'bulk_refused');
    ($this->client)()->getJson($url)->assertJsonPath('data.in_use_by.module', 'people_ledger')->assertJsonPath('data.can.update', true)->assertJsonPath('data.can.void', false);
    ($this->client)()->patchJson($url, ['description' => 'For his car', 'occurred_on' => '2026-03-02', 'tag_ids' => [tagOf($this->workspace, 't')->id], 'lines' => [['category_id' => categoryOf($this->workspace)->id]]])
        ->assertOk()->assertJsonPath('data.description', 'For his car');

    foreach ([['contact_id' => $sara->id], ['direction' => 'payable'], ['amount' => money(500000, 'USD')]] as $change) {
        ($this->client)()->patchJson("/api/v1/dues/{$id}", $change)->assertApiError(409, 'loan_is_recorded')->assertContract();
    }
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['title' => 'Car', 'amount' => money(520000), 'due_on' => '2026-09-01', 'notes' => 'x'])->assertOk();
    // One without a transaction is as free as any due.
    $old = ($this->lend)(['account_id' => null])->json('data.id');
    ($this->client)()->patchJson("/api/v1/dues/{$old}", ['contact_id' => $sara->id, 'direction' => 'payable'])->assertOk();
});

it('is not deleted while its money counts, or nobody would owe that', function () {
    $id = ($this->lend)(['amount' => money(30000)])->assertJsonPath('data.due.can.delete', false)->json('data.id');
    $delete = fn (string $due) => ($this->client)()->deleteJson("/api/v1/dues/{$due}");
    $canDelete = fn (string $path): array => array_column(array_column(($this->client)()->getJson("/api/v1/{$path}")->assertOk()->assertContract()->json('data'), 'can', 'id'), 'delete');
    $refused = function () use ($id, $delete) {
        $delete($id)->assertApiError(409, 'due_in_use')->assertContract()->assertJsonPath('error.details.module', 'people_ledger')->assertJsonPath('error.message', __('people_ledger::errors.due_of_loan'));
        expect(($this->counts)())->toBe([1, 1])->and(balanceOf($this->account))->toBe(970000);
        ($this->client)()->getJson("/api/v1/dues/{$id}")->assertContract()->assertJsonPath('data.can.delete', false)->assertJsonPath('data.can.update', true);
    };
    $refused();
    expect($canDelete('dues'))->toBe([false]);
    // No longer owed is not taken back: the money is still out of the account.
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => true])->assertOk()->assertJsonPath('data.can.delete', false);
    $refused();
    Features::disable($this->workspace, 'shared_expenses');
    Features::disable($this->workspace, 'people_ledger');
    $refused();
    Features::enable($this->workspace, 'people_ledger');

    ($this->cancel)($id)->assertOk()->assertJsonPath('data.due.can.delete', true);
    $delete($id)->assertNoContent();
    ($this->client)()->getJson("/api/v1/loans/{$id}")->assertNotFound()->assertContract();
    // One without a transaction left nothing behind.
    $old = ($this->lend)(['account_id' => null])->assertJsonPath('data.due.can.delete', true)->json('data.id');
    $delete($old)->assertNoContent();
    expect(($this->counts)())->toBe([0, 1])->and(balanceOf($this->account))->toBe(1000000);
});

it('does not open a loan again whose transaction is void', function () {
    $id = ($this->lend)()->json('data.id');
    $open = fn () => ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => false]);
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['is_cancelled' => true])->assertOk();
    // The money still counts.
    $open()->assertOk()->assertJsonPath('data.status', 'open');
    ($this->cancel)($id)->assertOk();
    $open()->assertApiError(409, 'loan_is_taken_back')->assertContract();
    ($this->client)()->getJson("/api/v1/dues/{$id}")->assertJsonPath('data.status', 'cancelled');
    ($this->client)()->patchJson("/api/v1/dues/{$id}", ['title' => 'By mistake'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    // One without a transaction is as free as any due.
    $old = ($this->lend)(['account_id' => null])->json('data.id');
    ($this->cancel)($old)->assertOk();
    ($this->client)()->patchJson("/api/v1/dues/{$old}", ['is_cancelled' => false])->assertOk()->assertJsonPath('data.status', 'open');
});

it('does not let the money of a loan pay another debt', function () {
    $loan = ($this->lend)()->json('data.id');
    $transaction = moneyOf($this->workspace, $loan)->id;
    $due = ($this->client)()->postJson('/api/v1/dues', dueData($this->karim, 500000, data: ['direction' => 'payable']))->assertCreated()->json('data.id');
    $link = fn () => ($this->client)()->postJson("/api/v1/dues/{$due}/settle", ['transaction_id' => $transaction]);
    $link()->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'people_ledger');
    ($this->client)()->getJson("/api/v1/dues/{$due}")->assertJsonPath('data.settled.amount', 0)->assertJsonPath('data.payments', []);
});

it('counts a transaction as income again when it is taken off the loan it was linked to', function () {
    $income = fn (): int => ($this->client)()->getJson('/api/v1/reports/trend?from=2026-03-01&to=2026-03-31')->assertOk()->json('data.totals.income.amount');
    $loan = ($this->lend)(['amount' => money(200000)])->json('data.id');
    $transaction = Transactions::income($this->workspace, $this->account, 200000);
    expect($income())->toBe(200000);
    $payment = ($this->client)()->postJson("/api/v1/dues/{$loan}/settle", ['transaction_id' => $transaction->id])->assertCreated()->json('meta.payment_id');
    expect($income())->toBe(0);
    ($this->client)()->deleteJson("/api/v1/dues/{$loan}/payments/{$payment}")->assertNoContent();
    expect($income())->toBe(200000);
});

it('lists the loans with filters and totals', function () {
    $sara = contactOf($this->workspace, 'Sara');
    $first = ($this->lend)(['due_on' => '2026-03-01'])->json('data.id');
    $second = ($this->lend)(['direction' => 'borrowed', 'contact_id' => $sara->id, 'amount' => money(80000), 'due_on' => '2026-04-01'])->json('data.id');
    $third = ($this->lend)(['account_id' => null, 'amount' => money(900)])->json('data.id');
    Tenants::as($this, $this->owner, $this->workspace)->postJson('/api/v1/dues', dueData($sara))->assertCreated();
    ($this->client)()->postJson("/api/v1/dues/{$second}/settle", ['account_id' => $this->account->id, 'amount' => money(30000)])->assertCreated();
    $list = fn (string $query = '') => ($this->client)()->getJson("/api/v1/loans?{$query}")->assertOk()->assertContract();
    $ids = fn (string $query = '') => array_column($list($query)->json('data'), 'id');

    expect($ids())->toBe([$third, $second, $first])->and($ids('sort=due_on'))->toBe([$first, $second, $third])
        ->and($ids('filter[direction]=borrowed'))->toBe([$second])->and($ids('filter[contact_id]='.strtoupper($sara->id)))->toBe([$second])
        ->and($ids('filter[status]=partial,settled'))->toBe([$second])->and($ids('filter[overdue]=true'))->toBe([$first])->and($ids('filter[overdue]=false'))->toBe([$third, $second]);
    $totals = $list()->json('meta.totals');
    expect($totals['receivable'])->toBe(['amount' => money(500900), 'remaining' => money(500900)])->and($totals['payable'])->toBe(['amount' => money(80000), 'remaining' => money(50000)]);
    $page = $list('limit=2&sort=due_on');
    expect($page->json('data.0.transaction.transaction_id'))->toBe(moneyOf($this->workspace, $first)->id)
        ->and($ids('limit=2&sort=due_on&cursor='.$page->json('meta.next_cursor')))->toBe([$third]);

    foreach (['filter[direction]=receivable', 'filter[status]=gone', 'filter[contact_id]=x', 'filter[overdue]=yes', 'sort=title', 'cursor=x', 'cursor='.base64_encode('{"due_sort":"x","id":"y","_pointsToNextItems":true}').'&sort=due_on'] as $bad) {
        ($this->client)()->getJson("/api/v1/loans?{$bad}")->assertApiError(422, 'validation_failed')->assertContract();
    }
});

it('asks for the rights of the loan, the due and the transaction', function () {
    $id = ($this->lend)()->json('data.id');
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->lend)([], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->cancel)($id, [], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->getJson("/api/v1/loans/{$id}")->assertOk()->assertJsonPath('data.can.cancel', false);
    ($this->client)($viewer)->getJson('/api/v1/people-balances')->assertOk();

    // A member lends, and cancels only what they recorded.
    $member = Tenants::member($this->workspace);
    ($this->cancel)($id, [], $member)->assertApiError(403, 'forbidden');
    ($this->cancel)(($this->lend)([], $member)->assertCreated()->json('data.id'), [], $member)->assertOk();

    $all = ['people_ledger.view', 'people_ledger.create', 'people_ledger.delete', 'dues.view', 'dues.create', 'dues.update', 'dues.manage', 'transactions.create', 'transactions.view', 'transactions.delete', 'transactions.manage', 'accounts.view'];
    $without = fn (string ...$keys) => Tenants::member($this->workspace, Tenants::role($this->workspace, uniqid(), array_values(array_diff($all, $keys))));
    foreach (['people_ledger.create', 'dues.create', 'transactions.create'] as $key) {
        ($this->lend)([], $without($key))->assertApiError(403, 'forbidden');
    }
    // Without an account there is no transaction to have the right for.
    ($this->lend)(['account_id' => null], $without('transactions.create'))->assertCreated();
    foreach (['people_ledger.delete', 'dues.update', 'dues.manage', 'transactions.delete', 'transactions.manage'] as $key) {
        ($this->cancel)($id, [], $without($key))->assertApiError(403, 'forbidden');
    }
    foreach (['people_ledger.view', 'dues.view'] as $key) {
        ($this->client)($without($key))->getJson('/api/v1/loans')->assertApiError(403, 'forbidden');
        ($this->client)($without($key))->getJson("/api/v1/loans/{$id}")->assertApiError(403, 'forbidden');
        ($this->client)($without($key))->getJson('/api/v1/people-balances')->assertApiError(403, 'forbidden')->assertContract();
    }
    ($this->client)($without('transactions.view'))->getJson("/api/v1/loans/{$id}")->assertOk()->assertJsonPath('data.transaction.is_hidden', true)->assertJsonPath('data.transaction.account', null);
    ($this->cancel)($id, [], $without())->assertOk();
});

it('does not exist in another workspace', function () {
    $id = ($this->lend)()->json('data.id');
    $other = Tenants::workspace();
    Features::enable($other, 'people_ledger');
    $client = fn () => Tenants::as($this, $other->owner, $other);
    $client()->getJson("/api/v1/loans/{$id}")->assertNotFound();
    $client()->postJson("/api/v1/loans/{$id}/cancel")->assertNotFound()->assertContract();
    $client()->postJson('/api/v1/loans', ['direction' => 'lent', 'contact_id' => $this->karim->id, 'amount' => money(1)])->assertValidationFailed(['contact_id']);
    $client()->postJson('/api/v1/loans', ['direction' => 'lent', 'contact_id' => contactOf($other)->id, 'amount' => money(1), 'account_id' => $this->account->id])->assertValidationFailed(['account_id']);
    // Neither a category nor a tag of ours goes on a loan of theirs.
    $account = Accounts::make($other, ['currency' => 'EGP']);
    $theirs = ['direction' => 'lent', 'contact_id' => contactOf($other)->id, 'amount' => money(1), 'account_id' => $account->id];
    $client()->postJson('/api/v1/loans', [...$theirs, 'category_id' => categoryOf($this->workspace)->id])->assertValidationFailed(['category_id'])->assertContract();
    $client()->postJson('/api/v1/loans', [...$theirs, 'tag_ids' => [tagOf($this->workspace, 'family')->id]])->assertValidationFailed(['tag_ids'])->assertContract();
    expect($client()->getJson('/api/v1/loans')->json('data'))->toBe([])->and($client()->getJson('/api/v1/people-balances')->json('data'))->toBe([]);

    RestrictedDatabaseRole::assume();
    expect($client()->getJson('/api/v1/loans')->assertOk()->json('data'))->toBe([])
        ->and(($this->client)()->getJson('/api/v1/people-balances')->assertOk()->json('data'))->toHaveCount(1);
});

it('is no loan when the due is another one', function () {
    $due = ($this->client)()->postJson('/api/v1/dues', dueData($this->karim))->json('data.id');
    ($this->client)()->getJson("/api/v1/loans/{$due}")->assertNotFound();
    ($this->cancel)($due)->assertNotFound();
});

it('keeps what is recorded while the module is off', function () {
    $id = ($this->lend)()->json('data.id');
    // It needs the ledger, and is on from the start too.
    Features::disable($this->workspace, 'shared_expenses');
    Features::disable($this->workspace, 'people_ledger');
    ($this->client)()->getJson('/api/v1/loans')->assertApiError(403, 'module_disabled')->assertContract();
    ($this->client)()->getJson('/api/v1/people-balances')->assertApiError(403, 'module_disabled');
    $transaction = moneyOf($this->workspace, $id);
    ($this->client)()->postJson("/api/v1/transactions/{$transaction->id}/void", ['reason' => 'x'])->assertApiError(409, 'transaction_in_use');
    $paid = ($this->client)()->postJson("/api/v1/dues/{$id}/settle", ['account_id' => $this->account->id])->assertCreated()->json('data.payments.0.transaction_id');
    ($this->client)()->getJson("/api/v1/transactions/{$paid}")->assertJsonPath('data.lines.0.category.name', 'مبالغ رُدّت إليّ');
});

it('does not ask the database for every loan of a list', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->client)()->getJson('/api/v1/loans')->assertOk();
        ($this->client)()->getJson('/api/v1/dues')->assertOk();
        ($this->client)()->getJson('/api/v1/people-balances')->assertOk();

        return count(DB::getQueryLog());
    };
    foreach (range(1, 2) as $n) {
        loanOf($this->workspace, contactOf($this->workspace, "A{$n}"), $this->account);
    }
    $queries();
    $few = $queries();
    foreach (range(1, 8) as $n) {
        loanOf($this->workspace, contactOf($this->workspace, "B{$n}"), $this->account, direction: $n % 2 ? 'lent' : 'borrowed');
    }
    expect($queries())->toBe($few);
});
