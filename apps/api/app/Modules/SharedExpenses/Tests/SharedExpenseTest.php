<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Money\Money;
use App\Modules\SharedExpenses\Http\Requests\ListSharedExpensesRequest;
use App\Modules\SharedExpenses\Http\Resources\SharedExpenseResource;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'locale' => 'ar']);
    Features::enable($this->workspace, 'people_ledger');
    Features::enable($this->workspace, 'shared_expenses');
    $this->owner = $this->workspace->owner;
    [$this->sara, $this->youssef] = [contactOf($this->workspace, 'Sara'), contactOf($this->workspace, 'Youssef')];
    $this->account = Accounts::make($this->workspace, [], 1000000);
    $this->food = categoryOf($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->shares = [['contact_id' => null], ['contact_id' => $this->sara->id], ['contact_id' => $this->youssef->id]];
    $this->body = ['title' => 'Dinner', 'account_id' => $this->account->id, 'amount' => money(135000), 'category_id' => $this->food->id, 'split_method' => 'equal', 'shares' => $this->shares];
    $this->split = fn (array $data = [], $user = null) => ($this->client)($user)->postJson('/api/v1/shared-expenses', [...$this->body, ...$data]);
    // One that is recorded.
    $this->recorded = fn (int $amount = 9000, array $data = []): Transaction => Transactions::expense($this->workspace, $this->account, $amount, ['lines' => [['category_id' => $this->food->id]], ...$data]);
    $this->splitRecorded = fn (string $id, array $data = [], $user = null) => ($this->client)($user)->postJson('/api/v1/shared-expenses', ['title' => 'Dinner', 'transaction_id' => $id, 'split_method' => 'equal', 'shares' => $this->shares, ...$data]);
    $this->change = fn (string $id, array $data, $user = null) => ($this->client)($user)->patchJson("/api/v1/shared-expenses/{$id}", $data);
    $this->pay = fn (string $due, ?int $amount = null, array $data = []) => ($this->client)()->postJson("/api/v1/dues/{$due}/settle", ['account_id' => $this->account->id, ...($amount === null ? [] : ['amount' => money($amount)]), ...$data]);
    $this->counts = fn (): array => Tenants::within($this->workspace, fn () => [SharedExpense::query()->count(), Due::query()->count(), Transaction::query()->count()]);
    $this->spent = fn (): int => ($this->client)()->getJson('/api/v1/reports/trend?from=2026-03-01&to=2026-03-31')->assertOk()->json('data.totals.expense.amount');
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
    assertSplitsAddUp($this->workspace);
});

it('records an expense and what each of the others owes', function () {
    $answer = ($this->split)(['due_on' => '2026-04-01', 'group_label' => 'Trip', 'occurred_on' => '2026-03-10', 'tag_ids' => [tagOf($this->workspace, 'x')->id]])->assertCreated()->assertContract();
    $data = $answer->json('data');
    expect([$data['total'], $data['own_part'], $data['others_part'], $data['still_owed']])->toBe([money(135000), money(45000), money(90000), money(90000)])
        ->and([$data['status'], $data['title'], $data['group_label'], $data['due_on'], $data['category']['id']])->toBe(['open', 'Dinner', 'Trip', '2026-04-01', $this->food->id])
        ->and(array_map(fn (array $share) => [$share['contact']['name'] ?? null, $share['amount']['amount'], $share['due']['status'] ?? null], $data['shares']))
        ->toBe([[null, 45000, null], ['Sara', 45000, 'open'], ['Youssef', 45000, 'open']])
        ->and($data['transaction'])->toBe(['id' => $data['transaction']['id'], 'account' => ['id' => $this->account->id, 'name' => $this->account->name, 'type' => $this->account->type], 'occurred_on' => '2026-03-10', 'description' => 'Dinner'])
        ->and($data['can'])->toBe(['update' => true, 'delete' => true, 'cancel_transaction' => true])
        ->and(balanceOf($this->account))->toBe(865000)->and(linesOf($this->workspace, $data['transaction']['id']))->toBe([['Food', 45000], ['paid_for_others', 90000]]);
    ($this->client)()->getJson("/api/v1/shared-expenses/{$data['id']}")->assertOk()->assertContract()->assertJsonPath('data', $data);

    $due = ($this->client)()->getJson("/api/v1/dues/{$data['shares'][1]['due']['id']}")->assertOk()->assertContract()->json('data');
    expect([$due['kind'], $due['direction'], $due['title'], $due['amount'], $due['due_on'], $due['origin']])
        ->toBe(['shared_expense', 'receivable', 'Dinner', money(45000), '2026-04-01', ['type' => 'shared_expense', 'id' => $data['id']]])
        ->and($due['can'])->toBe(['update' => false, 'cancel' => false, 'delete' => false, 'settle' => true]);
});

it('counts only the own part as spending, and nothing that comes back as income', function () {
    $data = ($this->split)()->json('data');
    ($this->pay)($data['shares'][1]['due']['id'], 20000)->assertCreated()->assertContract();
    ($this->pay)($data['shares'][2]['due']['id'])->assertCreated();
    $report = fn (string $name) => ($this->client)()->getJson("/api/v1/reports/{$name}?from=2026-03-01&to=2026-03-31")->assertOk()->json('data');
    expect($report('trend')['totals'])->toBe(['income' => money(0), 'expense' => money(45000), 'net' => money(-45000)])
        ->and($report('cash-flow')['totals']['loans_in'])->toBe(money(65000))->and($report('cash-flow')['totals']['loans_out'])->toBe(money(90000));
    $now = ($this->client)()->getJson("/api/v1/shared-expenses/{$data['id']}")->json('data');
    expect($now['still_owed'])->toBe(money(25000))->and($now['status'])->toBe('open')->and(array_column(array_column($now['shares'], 'due'), 'status'))->toBe(['partial', 'settled'])
        ->and($now['can'])->toBe(['update' => true, 'delete' => false, 'cancel_transaction' => false]);
    ($this->pay)($data['shares'][1]['due']['id'])->assertCreated();
    ($this->client)()->getJson("/api/v1/shared-expenses/{$data['id']}")->assertJsonPath('data.status', 'settled')->assertJsonPath('data.still_owed', money(0));
    ($this->client)()->getJson('/api/v1/people-balances')->assertJsonPath('data', []);
});

it('splits by amount and by percentage', function () {
    $shares = fn (string $field, array $values) => array_map(fn (array $share, mixed $value) => [...$share, $field => $value], $this->shares, $values);
    $exact = ($this->split)(['amount' => money(1000), 'split_method' => 'exact', 'shares' => $shares('amount', [money(1), money(499), money(500)])])->assertCreated()->assertContract()->json('data');
    expect(array_column($exact['shares'], 'amount'))->toBe([money(1), money(499), money(500)])->and(array_column($exact['shares'], 'percent'))->toBe([null, null, null]);
    $percent = ($this->split)(['amount' => money(1001), 'split_method' => 'percent', 'shares' => $shares('percent', ['33.33', '16.7', '49.97'])])->assertCreated()->assertContract()->json('data');
    expect(array_column($percent['shares'], 'amount'))->toBe([money(334), money(167), money(500)])->and(array_column($percent['shares'], 'percent'))->toBe(['33.33', '16.70', '49.97']);
});

it('lets the others have all of it', function (Closure $shares) {
    $data = ($this->split)(['amount' => money(1000), 'split_method' => 'exact', 'shares' => $shares($this->sara->id)])->assertCreated()->assertContract()
        ->assertJsonPath('data.own_part', money(0))->assertJsonPath('data.category.id', $this->food->id)->json('data');
    expect(linesOf($this->workspace, $data['transaction']['id']))->toBe([['paid_for_others', 1000]])->and(($this->spent)())->toBe(0);
    // An own part again: the category comes back.
    ($this->change)($data['id'], ['split_method' => 'equal', 'shares' => $this->shares])->assertOk()->assertContract();
    expect(linesOf($this->workspace, $data['transaction']['id']))->toBe([['Food', 334], ['paid_for_others', 666]]);
    ($this->change)($data['id'], ['split_method' => 'exact', 'shares' => $shares($this->sara->id)])->assertOk();
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$data['id']}")->assertNoContent();
    expect(linesOf($this->workspace, $data['transaction']['id']))->toBe([['Food', 1000]])->and(($this->spent)())->toBe(1000);
})->with([
    'without a share of the own' => [fn (string $id) => [['contact_id' => $id, 'amount' => money(1000)]]],
    'with one of zero' => [fn (string $id) => [['contact_id' => $id, 'amount' => money(1000)], ['amount' => money(0)]]],
]);

it('splits an expense that is recorded, and keeps what its line said', function () {
    $note = 'With the big table';
    $expense = ($this->recorded)(9001, ['lines' => [['category_id' => $this->food->id, 'note' => $note]], 'description' => 'Rest. 12']);
    expect(($this->spent)())->toBe(9001);
    $data = ($this->splitRecorded)(strtoupper($expense->id))->assertCreated()->assertContract()->json('data');
    expect($data['transaction']['id'])->toBe($expense->id)->and($data['category']['id'])->toBe($this->food->id)->and($data['transaction']['description'])->toBe('Rest. 12')
        ->and(($this->spent)())->toBe(3001)->and(($this->counts)())->toBe([1, 2, 1])
        ->and(stored($this->workspace, $expense)->lines->pluck('note')->all())->toBe([$note, null]);

    // It goes with the only line there is, and comes back.
    ($this->change)($data['id'], ['split_method' => 'equal', 'shares' => [['contact_id' => $this->sara->id]]])->assertOk();
    expect(stored($this->workspace, $expense)->lines->pluck('note')->all())->toBe([$note]);
    ($this->change)($data['id'], ['split_method' => 'equal', 'shares' => $this->shares])->assertOk();
    expect(stored($this->workspace, $expense)->lines->pluck('note')->all())->toBe([$note, null]);
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$data['id']}")->assertNoContent();
    expect(stored($this->workspace, $expense)->lines->map->only(['category_id', 'amount', 'note'])->all())->toBe([['category_id' => $this->food->id, 'amount' => 9001, 'note' => $note]])
        ->and(($this->spent)())->toBe(9001)->and(balanceOf($this->account))->toBe(990999);
    // Free again, and split again under another category.
    ($this->splitRecorded)($expense->id, ['category_id' => null])->assertCreated()->assertJsonPath('data.category', null);
});

it('refuses an expense it cannot split', function (Closure $of, int $status, string $code) {
    $id = $of($this);
    $before = ($this->counts)();
    ($this->splitRecorded)($id)->assertApiError($status, $code)->assertContract();
    expect(($this->counts)())->toBe($before);
})->with([
    'one that is not there' => [fn () => '01jabcdefghjkmnpqrstvwxyz0', 422, 'validation_failed'],
    'a draft' => [fn ($test) => ($test->recorded)(100, ['status' => 'draft'])->id, 422, 'validation_failed'],
    'an income' => [fn ($test) => Transactions::income($test->workspace, $test->account, 100)->id, 422, 'validation_failed'],
    'one that is split' => [fn ($test) => splitOf($test->workspace, $test->account, $test->sara)->transaction_id, 409, 'expense_already_split'],
    'one with several lines' => [fn ($test) => ($test->recorded)(100, ['lines' => [['amount' => $m = Money::of(50, 'EGP')], ['amount' => $m]]])->id, 409, 'expense_has_several_lines'],
    'one that pays a due' => [function ($test) {
        $expense = ($test->recorded)();
        $due = ($test->client)()->postJson('/api/v1/dues', dueData($test->sara, 9000, data: ['direction' => 'payable']))->assertCreated()->json('data.id');
        ($test->client)()->postJson("/api/v1/dues/{$due}/settle", ['transaction_id' => $expense->id])->assertCreated();

        return $expense->id;
    }, 409, 'expense_pays_due'],
    'money that was lent' => [fn ($test) => moneyOf($test->workspace, loanOf($test->workspace, $test->sara, $test->account))->id, 409, 'expense_is_not_spending'],
]);

it('refuses bad input and records nothing', function (array|Closure $data, string $field) {
    $shares = fn (string $key, mixed ...$values) => array_map(fn (array $share, mixed $value) => [...$share, $key => $value], $this->shares, $values);
    ($this->split)($data instanceof Closure ? $data($shares, $this->sara->id) : $data)->assertValidationFailed([$field])->assertContract();
    expect(($this->counts)())->toBe([0, 0, 0]);
})->with([
    'no title' => [['title' => ''], 'title'],
    'an unknown method' => [['split_method' => 'fair'], 'split_method'],
    'no shares' => [['shares' => []], 'shares'],
    'too many shares' => [['shares' => array_fill(0, 51, [])], 'shares'],
    'only the own part' => [['shares' => [['contact_id' => null]]], 'shares'],
    'two own parts' => [fn () => fn ($shares, $id) => ['shares' => [[], ['contact_id' => $id], ['contact_id' => null]]], 'shares.2.contact_id'],
    'somebody twice' => [fn () => fn ($shares, $id) => ['shares' => [['contact_id' => $id], ['contact_id' => strtoupper($id)]]], 'shares.1.contact_id'],
    'an unknown contact' => [['shares' => [['contact_id' => '01jabcdefghjkmnpqrstvwxyz0']]], 'shares.0.contact_id'],
    'an amount where all are equal' => [fn () => fn ($shares) => ['shares' => $shares('amount', money(1), money(1), money(1))], 'shares.0.amount'],
    'a percentage where amounts are named' => [fn () => fn ($shares) => ['split_method' => 'exact', 'shares' => $shares('percent', '50', '25', '25')], 'shares.0.percent'],
    'no amount' => [['split_method' => 'exact'], 'shares.0.amount'],
    'amounts that are too little' => [fn () => fn ($shares) => ['split_method' => 'exact', 'shares' => $shares('amount', money(1), money(1), money(1))], 'shares'],
    'an amount in another currency' => [fn () => fn ($shares) => ['split_method' => 'exact', 'shares' => $shares('amount', money(134998), money(1), money(1, 'USD'))], 'shares.2.amount'],
    'an amount below zero' => [fn () => fn ($shares) => ['split_method' => 'exact', 'shares' => $shares('amount', money(135001), money(-1), money(0))], 'shares.1.amount'],
    'a contact with nothing' => [fn () => fn ($shares) => ['split_method' => 'exact', 'shares' => $shares('amount', money(135000), money(0), money(0))], 'shares.1.amount'],
    'more people than minor units' => [['amount' => money(2)], 'shares.2.contact_id'],
    'percentages below 100' => [fn () => fn ($shares) => ['split_method' => 'percent', 'shares' => $shares('percent', '33.33', '33.33', '33.33')], 'shares'],
    'a percentage as a number' => [fn () => fn ($shares) => ['split_method' => 'percent', 'shares' => $shares('percent', 50.5, '24.5', '25')], 'shares.0.percent'],
    'three decimals' => [fn () => fn ($shares) => ['split_method' => 'percent', 'shares' => $shares('percent', '33.334', '33.333', '33.333')], 'shares.0.percent'],
    'a day that is none' => [['due_on' => '2026-02-30'], 'due_on'],
    'a long label' => [['group_label' => str_repeat('a', 61)], 'group_label'],
    'an unknown account' => [['account_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'account_id'],
    'no amount at all' => [['amount' => null], 'amount'],
    'a day to come' => [['occurred_on' => '2026-03-16'], 'occurred_on'],
    'an unknown category' => [['category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
    'an expense that is there and a new one' => [['transaction_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'amount'],
]);

it('takes no category that does not count, or of the other kind', function () {
    $id = ($this->split)()->json('data.id');
    $others = Tenants::within($this->workspace, fn () => Category::query()->where('system_key', 'paid_for_others')->sole()->id);
    foreach ([$others, categoryOf($this->workspace, 'Pay', 'income')->id] as $category) {
        ($this->split)(['category_id' => $category])->assertValidationFailed(['category_id'])->assertContract();
        ($this->change)($id, ['category_id' => $category])->assertValidationFailed(['category_id'])->assertContract();
    }
});

it('records nothing when a rule of the workspace holds the expense back', function () {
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
    ($this->split)()->assertApiError(409, 'split_needs_approval')->assertContract();
    expect(($this->counts)())->toBe([0, 0, 0]);
});

it('changes the words, the day and the category, and the dues follow', function () {
    $data = ($this->split)()->json('data');
    $home = categoryOf($this->workspace, 'Home');
    $new = ($this->change)($data['id'], ['title' => 'Lunch', 'group_label' => 'Work', 'due_on' => '2026-05-01', 'category_id' => $home->id])->assertOk()->assertContract()->json('data');
    expect([$new['title'], $new['group_label'], $new['due_on'], $new['category']['id']])->toBe(['Lunch', 'Work', '2026-05-01', $home->id])
        ->and($new['shares'])->toBe($data['shares'])->and(linesOf($this->workspace, $data['transaction']['id']))->toBe([['Home', 45000], ['paid_for_others', 90000]]);
    ($this->client)()->getJson("/api/v1/dues/{$data['shares'][1]['due']['id']}")->assertJsonPath('data.title', 'Lunch')->assertJsonPath('data.due_on', '2026-05-01');
    ($this->change)($data['id'], ['category_id' => null, 'due_on' => null, 'group_label' => null])->assertOk()->assertJsonPath('data.category', null)->assertJsonPath('data.due_on', null);
    expect(logOf($this->workspace, $data['id'])->map->only(['action', 'user_id'])->all())
        ->toBe([['action' => 'shared_expense.created', 'user_id' => $this->owner->id], ['action' => 'shared_expense.updated', 'user_id' => $this->owner->id], ['action' => 'shared_expense.updated', 'user_id' => $this->owner->id]]);
    // Nothing is different: nothing is written.
    ($this->change)($data['id'], [])->assertOk();
    expect(logOf($this->workspace, $data['id']))->toHaveCount(3);
    foreach ([['title' => null], ['shares' => $this->shares], ['split_method' => 'equal'], ['transaction_id' => $data['transaction']['id']], ['amount' => money(1)]] as $bad) {
        ($this->change)($data['id'], $bad)->assertApiError(422, 'validation_failed')->assertContract();
    }
});

it('changes who pays what', function () {
    $data = ($this->split)()->json('data');
    [$saras, $youssefs] = [$data['shares'][1]['due']['id'], $data['shares'][2]['due']['id']];
    $mona = contactOf($this->workspace, 'Mona');
    $new = ($this->change)($data['id'], ['split_method' => 'exact', 'shares' => [
        ['contact_id' => $mona->id, 'amount' => money(100000)], ['contact_id' => $this->sara->id, 'amount' => money(30000)], ['contact_id' => null, 'amount' => money(5000)],
    ]])->assertOk()->assertContract()->json('data');
    expect(array_column($new['shares'], 'amount'))->toBe([money(100000), money(30000), money(5000)])->and($new['shares'][1]['due']['id'])->toBe($saras)
        ->and($new['own_part'])->toBe(money(5000))->and(($this->spent)())->toBe(5000);
    ($this->client)()->getJson("/api/v1/dues/{$youssefs}")->assertJsonPath('data.status', 'cancelled');
    ($this->client)()->getJson("/api/v1/contacts/{$this->youssef->id}/balance")->assertOk()->assertJsonMissing(['amount' => 45000]);

    // An archived contact stays with their share, and gets none.
    ($this->client)()->patchJson("/api/v1/contacts/{$mona->id}", ['is_archived' => true])->assertOk();
    ($this->change)($data['id'], ['split_method' => 'equal', 'shares' => [['contact_id' => $mona->id], ['contact_id' => $this->sara->id]]])->assertOk()->assertJsonPath('data.own_part', money(0));
    ($this->change)($data['id'], ['split_method' => 'equal', 'shares' => $this->shares])->assertOk();
    ($this->change)($data['id'], ['split_method' => 'equal', 'shares' => [['contact_id' => $mona->id], ['contact_id' => $this->sara->id]]])->assertValidationFailed(['shares.0.contact_id'])->assertContract();
});

it('keeps what somebody has paid', function (string $status) {
    $data = ($this->split)()->json('data');
    $due = $data['shares'][1]['due']['id'];
    $payment = ($this->pay)($due, 20000, ['status' => $status])->assertCreated()->json('meta.payment_id');
    $others = [['contact_id' => null], ['contact_id' => $this->youssef->id]];
    ($this->change)($data['id'], ['split_method' => 'equal', 'shares' => $others])->assertApiError(409, 'due_has_payments')->assertContract()->assertJsonPath('error.details.contact_id', $this->sara->id);
    foreach (['', '?cancel_transaction=true'] as $query) {
        ($this->client)()->deleteJson("/api/v1/shared-expenses/{$data['id']}{$query}")->assertApiError(409, 'due_has_payments')->assertContract()->assertJsonPath('error.details.contact_id', $this->sara->id);
    }
    $with = fn (int $amount) => ($this->change)($data['id'], ['split_method' => 'exact', 'shares' => [['contact_id' => $this->sara->id, 'amount' => money($amount)], ['contact_id' => $this->youssef->id, 'amount' => money(135000 - $amount)]]]);
    $with(19999)->assertValidationFailed(['shares.0.amount'])->assertContract();
    ($this->change)($data['id'], ['split_method' => 'percent', 'shares' => [['percent' => '90'], ['contact_id' => $this->sara->id, 'percent' => '10']]])->assertValidationFailed(['shares.1.percent'])->assertContract();
    expect(($this->client)()->getJson("/api/v1/shared-expenses/{$data['id']}")->json('data.shares.1.amount'))->toBe(money(45000));
    $with(20000)->assertOk()->assertJsonPath('data.shares.0.due.status', $status === 'posted' ? 'settled' : 'open')->assertJsonPath('data.shares.0.due.waiting', money($status === 'posted' ? 0 : 20000));

    ($this->client)()->deleteJson("/api/v1/dues/{$due}/payments/{$payment}")->assertNoContent();
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$data['id']}")->assertNoContent();
})->with(['posted', 'draft']);

it('removes the split, with the expense or without it', function () {
    [$one, $two] = [($this->split)()->json('data'), ($this->split)(['amount' => money(3000)])->json('data')];
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$one['id']}?cancel_transaction=perhaps")->assertValidationFailed(['cancel_transaction']);
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$one['id']}?cancel_transaction=false")->assertNoContent();
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$two['id']}?cancel_transaction=true")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/shared-expenses/{$one['id']}")->assertNotFound()->assertContract();
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$one['id']}")->assertNotFound()->assertContract();
    expect(balanceOf($this->account))->toBe(865000)->and(stored($this->workspace, $one['transaction']['id'])->status)->toBe('posted')->and(stored($this->workspace, $two['transaction']['id'])->status)->toBe('void')
        ->and(($this->client)()->getJson('/api/v1/dues?filter[status]=open,partial')->json('data'))->toBe([])
        ->and(linesOf($this->workspace, $one['transaction']['id']))->toBe([['Food', 135000]]);
});

it('removes a split whose category is archived meanwhile', function () {
    $some = ($this->split)()->json('data');
    $none = ($this->split)(['shares' => [['contact_id' => $this->sara->id]]])->json('data');
    ($this->client)()->patchJson("/api/v1/categories/{$this->food->id}", ['is_archived' => true])->assertOk();
    ($this->change)($none['id'], ['split_method' => 'equal', 'shares' => $this->shares])->assertValidationFailed(['category_id'])->assertContract();
    ($this->change)($some['id'], ['split_method' => 'equal', 'shares' => [['contact_id' => null], ['contact_id' => $this->sara->id]]])->assertOk();
    foreach ([$some, $none] as $data) {
        ($this->client)()->deleteJson("/api/v1/shared-expenses/{$data['id']}")->assertNoContent();
    }
    expect(linesOf($this->workspace, $some['transaction']['id']))->toBe([['Food', 135000]])->and(linesOf($this->workspace, $none['transaction']['id']))->toBe([[null, 135000]]);
});

it('keeps the expense as it is split', function () {
    $data = ($this->split)()->json('data');
    $url = "/api/v1/transactions/{$data['transaction']['id']}";
    [$own, $others] = array_column(($this->client)()->getJson($url)->assertOk()->assertJsonPath('data.in_use_by.module', 'shared_expenses')->assertJsonPath('data.can.void', false)->assertJsonPath('data.can.update', true)->json('data.lines'), 'id');
    $refused = [
        ['amount' => money(1), 'lines' => [['id' => $own]]], ['account_id' => Accounts::make($this->workspace)->id], ['type' => 'income', 'lines' => [['id' => $own, 'category_id' => null]]],
        ['lines' => [['id' => $own, 'category_id' => null], ['id' => $others]]], ['lines' => [['id' => $own, 'amount' => money(45001)], ['id' => $others, 'amount' => money(89999)]]],
        ['lines' => [['id' => $own, 'amount' => money(135000)]]], ['lines' => [['category_id' => $this->food->id]]],
        ['lines' => [['id' => $own], ['id' => $others, 'amount' => money(89999)], ['amount' => money(1)]]],
    ];
    foreach ($refused as $change) {
        ($this->client)()->patchJson($url, $change)->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'shared_expenses');
    }
    ($this->client)()->postJson("{$url}/void", ['reason' => 'x'])->assertApiError(409, 'transaction_in_use');
    ($this->client)()->postJson('/api/v1/transactions/bulk', ['ids' => [$data['transaction']['id']], 'action' => 'void', 'reason' => 'x'])->assertApiError(422, 'bulk_refused');
    // What it was, when and for whom may change, also the note of a line.
    ($this->client)()->patchJson($url, ['description' => 'Fish', 'occurred_on' => '2026-03-02', 'contact_id' => $this->sara->id, 'tag_ids' => [tagOf($this->workspace, 't')->id], 'lines' => [['id' => $own, 'note' => 'Mine'], ['id' => $others]]])
        ->assertOk()->assertJsonPath('data.lines.0.note', 'Mine')->assertJsonPath('data.occurred_on', '2026-03-02');
    ($this->client)()->deleteJson("/api/v1/categories/{$this->food->id}")->assertApiError(409, 'category_in_use');
    // The dues belong to the split.
    ($this->client)()->patchJson("/api/v1/dues/{$data['shares'][1]['due']['id']}", ['amount' => money(1)])->assertApiError(409, 'due_has_origin');

    // Also while the module is off: the way back is settling at /dues.
    Features::disable($this->workspace, 'shared_expenses');
    ($this->client)()->getJson('/api/v1/shared-expenses')->assertApiError(403, 'module_disabled')->assertContract();
    ($this->client)()->postJson("{$url}/void", ['reason' => 'x'])->assertApiError(409, 'transaction_in_use');
    ($this->pay)($data['shares'][1]['due']['id'])->assertCreated();
});

it('does not let an expense that is split pay a debt as well', function () {
    $data = ($this->split)()->json('data');
    $due = ($this->client)()->postJson('/api/v1/dues', dueData($this->sara, 135000, data: ['direction' => 'payable']))->assertCreated()->json('data.id');
    $link = fn () => ($this->client)()->postJson("/api/v1/dues/{$due}/settle", ['transaction_id' => $data['transaction']['id']]);
    $link()->assertApiError(409, 'transaction_in_use')->assertContract()->assertJsonPath('error.details.module', 'shared_expenses');
    ($this->client)()->getJson("/api/v1/dues/{$due}")->assertJsonPath('data.settled.amount', 0);
    ($this->client)()->deleteJson("/api/v1/shared-expenses/{$data['id']}")->assertNoContent();
    $link()->assertCreated()->assertJsonPath('data.status', 'settled');
});

it('is only for personal workspaces', function () {
    $company = Tenants::workspace(attributes: ['type' => 'business']);
    $client = fn () => Tenants::as($this, $company->owner, $company);
    $client()->getJson('/api/v1/me/capabilities')->assertOk()->assertJsonPath('modules.shared_expenses.state', 'unavailable');
    $client()->getJson('/api/v1/shared-expenses')->assertApiError(403, 'module_disabled');
});

it('lists what was split with filters', function () {
    $first = ($this->split)(['occurred_on' => '2026-03-01', 'group_label' => 'Trip'])->json('data');
    $third = ($this->split)(['occurred_on' => '2026-03-14', 'shares' => [['contact_id' => $this->sara->id]]])->json('data');
    $second = ($this->split)(['occurred_on' => '2026-03-05', 'shares' => [['contact_id' => null], ['contact_id' => $this->youssef->id]]])->json('data');
    ($this->pay)($second['shares'][1]['due']['id'])->assertCreated();
    $list = fn (string $query = '') => ($this->client)()->getJson("/api/v1/shared-expenses?{$query}")->assertOk()->assertContract();
    $ids = fn (string $query = '') => array_column($list($query)->json('data'), 'id');
    expect($ids())->toBe([$third['id'], $second['id'], $first['id']])
        ->and($ids('filter[contact_id]='.strtoupper($this->youssef->id)))->toBe([$second['id'], $first['id']])->and($ids('filter[group_label]=Trip'))->toBe([$first['id']])
        ->and($ids('filter[status]=open'))->toBe([$third['id'], $first['id']])->and($ids('filter[status]=settled'))->toBe([$second['id']])
        ->and($ids('filter[occurred_on][from]=2026-03-05&filter[occurred_on][to]=2026-03-13'))->toBe([$second['id']])
        ->and($ids('filter[transaction_id]='.$first['transaction']['id']))->toBe([$first['id']])->and($list('filter[group_label]=Trip')->json('data.0'))->toBe($first);
    $page = $list('limit=2');
    expect($ids('limit=2&cursor='.$page->json('meta.next_cursor')))->toBe([$first['id']]);
    foreach (['filter[status]=partial', 'filter[contact_id]=x', 'filter[occurred_on][from]=yesterday', 'filter[group_label][]=x', 'limit=0', 'cursor=x'] as $bad) {
        ($this->client)()->getJson("/api/v1/shared-expenses?{$bad}")->assertApiError(422, 'validation_failed')->assertContract();
    }
});

it('refuses a cursor with a day that is none', function () {
    // In a savepoint, because it ends the database transaction it is in, and a test runs in one.
    $forged = new Request(['cursor' => base64_encode('{"expenses.occurred_on":"x","shared_expenses.id":"y","_pointsToNextItems":true}')]);
    $list = ListSharedExpensesRequest::createFrom(new Request);
    $list->setValidator(Validator::make([], []));
    expect(fn () => Tenants::within($this->workspace, fn () => DB::transaction(fn () => CursorPage::respond($list->sharedExpenses($this->owner->id), $forged, SharedExpenseResource::class)), as: $this->owner))
        ->toThrow(fn (ApiException $e) => expect($e->status)->toBe(422));
});

it('asks for the rights of the split, the dues and the expense', function () {
    $data = ($this->split)()->json('data');
    $url = "/api/v1/shared-expenses/{$data['id']}";
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->client)($viewer)->getJson($url)->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false, 'cancel_transaction' => false]);
    ($this->split)([], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->change)($data['id'], ['title' => 'x'], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->deleteJson($url)->assertApiError(403, 'forbidden')->assertContract();

    // A member splits, and changes only what they split of what they recorded.
    $member = Tenants::member($this->workspace);
    ($this->change)($data['id'], ['title' => 'x'], $member)->assertApiError(403, 'forbidden');
    ($this->splitRecorded)(($this->recorded)()->id, user: $member)->assertApiError(403, 'forbidden');
    $theirs = ($this->split)([], $member)->assertCreated()->json('data');
    ($this->change)($theirs['id'], ['title' => 'x'], $member)->assertOk();
    // Also the due of somebody whom an admin added.
    ($this->change)($theirs['id'], ['split_method' => 'equal', 'shares' => [...$this->shares, ['contact_id' => contactOf($this->workspace, 'Mona')->id]]])->assertOk();
    ($this->change)($theirs['id'], ['title' => 'y'], $member)->assertOk();
    ($this->client)($member)->deleteJson("/api/v1/shared-expenses/{$theirs['id']}?cancel_transaction=true")->assertNoContent();

    $all = ['shared_expenses.view', 'shared_expenses.create', 'shared_expenses.update', 'shared_expenses.delete', 'shared_expenses.manage', 'dues.view', 'dues.create', 'dues.update', 'transactions.create', 'transactions.view', 'transactions.update', 'transactions.delete', 'transactions.manage', 'accounts.view'];
    $without = fn (string ...$keys) => Tenants::member($this->workspace, Tenants::role($this->workspace, uniqid(), array_values(array_diff($all, $keys))));
    foreach (['shared_expenses.view', 'dues.view', 'transactions.view'] as $key) {
        ($this->client)($without($key))->getJson('/api/v1/shared-expenses')->assertApiError(403, 'forbidden');
        ($this->client)($without($key))->getJson($url)->assertApiError(403, 'forbidden');
    }
    foreach (['shared_expenses.create', 'dues.create', 'transactions.create'] as $key) {
        ($this->split)([], $without($key))->assertApiError(403, 'forbidden');
    }
    $other = ($this->recorded)()->id;
    ($this->splitRecorded)($other, user: $without('transactions.update'))->assertApiError(403, 'forbidden');
    ($this->splitRecorded)($other, user: $without('transactions.create'))->assertCreated();
    foreach (['shared_expenses.update', 'shared_expenses.manage', 'dues.create', 'dues.update', 'transactions.update', 'transactions.manage'] as $key) {
        ($this->change)($data['id'], ['title' => 'x'], $without($key))->assertApiError(403, 'forbidden');
    }
    foreach (['shared_expenses.delete', 'shared_expenses.manage', 'dues.update', 'transactions.update'] as $key) {
        ($this->client)($without($key))->deleteJson($url)->assertApiError(403, 'forbidden');
    }
    ($this->client)($without('transactions.delete'))->deleteJson("{$url}?cancel_transaction=true")->assertApiError(403, 'forbidden');
    ($this->client)($without('transactions.delete'))->deleteJson($url)->assertNoContent();
});

it('does not exist in another workspace', function () {
    $data = ($this->split)()->json('data');
    $other = Tenants::workspace();
    Features::enable($other, 'people_ledger');
    Features::enable($other, 'shared_expenses');
    $client = fn () => Tenants::as($this, $other->owner, $other);
    $client()->getJson("/api/v1/shared-expenses/{$data['id']}")->assertNotFound();
    $client()->patchJson("/api/v1/shared-expenses/{$data['id']}", ['title' => 'x'])->assertNotFound()->assertContract();
    $client()->deleteJson("/api/v1/shared-expenses/{$data['id']}")->assertNotFound();
    expect($client()->getJson('/api/v1/shared-expenses')->json('data'))->toBe([]);
    $mine = ['contact_id' => contactOf($other)->id];
    $client()->postJson('/api/v1/shared-expenses', ['title' => 'x', 'transaction_id' => ($this->recorded)()->id, 'split_method' => 'equal', 'shares' => [$mine]])->assertValidationFailed(['transaction_id']);
    $client()->postJson('/api/v1/shared-expenses', [...$this->body, 'category_id' => null, 'shares' => [$mine]])->assertValidationFailed(['account_id']);
    $account = Accounts::make($other, [], 1000);
    $client()->postJson('/api/v1/shared-expenses', [...$this->body, 'category_id' => null, 'account_id' => $account->id, 'amount' => money(100, $account->currency)])->assertValidationFailed(['shares.1.contact_id', 'shares.2.contact_id']);

    // Nothing of ours goes on a split of theirs, a new one or one that is there.
    $body = [...$this->body, 'category_id' => null, 'account_id' => $account->id, 'amount' => money(100, $account->currency), 'shares' => [$mine]];
    $client()->postJson('/api/v1/shared-expenses', [...$body, 'category_id' => $this->food->id])->assertValidationFailed(['category_id'])->assertContract();
    $client()->postJson('/api/v1/shared-expenses', [...$body, 'tag_ids' => [tagOf($this->workspace, 'family')->id]])->assertValidationFailed(['tag_ids'])->assertContract();
    $url = '/api/v1/shared-expenses/'.$client()->postJson('/api/v1/shared-expenses', [...$body, 'shares' => [['contact_id' => null], $mine]])->assertCreated()->json('data.id');
    $before = $client()->getJson($url)->json('data');
    $client()->patchJson($url, ['category_id' => $this->food->id])->assertValidationFailed(['category_id'])->assertContract();
    $client()->patchJson($url, ['split_method' => 'equal', 'shares' => [$mine, ['contact_id' => $this->sara->id]]])->assertValidationFailed(['shares.1.contact_id'])->assertContract();
    expect($client()->getJson($url)->json('data'))->toBe($before);
});

it('records once for one key', function () {
    $send = fn () => ($this->client)()->postJson('/api/v1/shared-expenses', $this->body, ['Idempotency-Key' => 'split-1'])->assertCreated()->json('data.id');
    expect($send())->toBe($send())->and(($this->counts)())->toBe([1, 2, 1]);
});

it('does not ask the database for every one of a list', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->client)()->getJson('/api/v1/shared-expenses')->assertOk();
        ($this->client)()->getJson('/api/v1/transactions')->assertOk();

        return count(DB::getQueryLog());
    };
    splitOf($this->workspace, $this->account, [$this->sara]);
    $queries();
    $few = $queries();
    foreach (range(1, 6) as $n) {
        splitOf($this->workspace, $this->account, [$this->sara, $this->youssef, contactOf($this->workspace, "B{$n}")]);
    }
    expect($queries())->toBe($few);
});
