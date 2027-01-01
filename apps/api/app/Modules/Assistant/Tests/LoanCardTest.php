<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Budgets\Jobs\CheckBudgets;
use App\Modules\Categories\Models\Category;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
    chatting($this);
    Features::enable($this->workspace, 'people_ledger');
    $this->ahmed = made($this, 'contacts', ['name' => 'Ahmed', 'is_person' => true]);
    $this->lent = fn (int $amount = 50000, array $data = []): array => made($this, 'loans', ['direction' => 'lent', 'contact_id' => $this->ahmed['id'], 'amount' => egp($amount), 'account_id' => $this->cash->id, ...$data]);
    $this->cashNow = fn (): int => Tenants::within($this->workspace, fn () => Account::query()->findOrFail($this->cash->id)->current_balance->amount);
    // [income, spending] of everything, as the reports count it.
    $this->counted = fn (): array => array_map(fn (string $type): int => api($this)->getJson("/api/v1/reports/by-category?type={$type}&from=2026-12-01&to=2026-12-31")->assertOk()->json('data.total.amount'), ['income', 'expense']);
});

it('prepares money that is lent, saves nothing, and saves it on the tap', function () {
    Features::enable($this->workspace, 'budgets');
    Queue::fake([CheckBudgets::class]);
    $action = proposed($this, 'save_loan', ['direction' => 'lent', 'contact_id' => $this->ahmed['id'], 'amount' => '500', 'account_id' => $this->cash->id, 'due_on' => '2027-02-01']);
    expect($action['card'])->toMatchArray(['title' => 'Money you lend', 'icon' => 'handshake', 'summary' => 'Ahmed', 'amount' => egp(50000), 'sign' => 0, 'is_danger' => false, 'button' => 'Save', 'link' => null, 'note' => 'They owe you this until it is paid back. It does not count as spending.'])
        ->and(rows($action['card']))->toBe(['To' => 'Ahmed', 'From the account' => 'Cash', 'For' => 'Money lent', 'Date' => '2026-12-31', 'To be paid back by' => '2027-02-01'])
        ->and(read($this, 'loans'))->toBe([])->and(transactionsOf($this))->toBe(0)->and(($this->cashNow)())->toBe(100000)
        // Not even the category that the app makes for it.
        ->and(Tenants::within($this->workspace, fn () => Category::query()->where('system_key', 'loan_lent')->exists()))->toBeFalse();
    Queue::assertNothingPushed();

    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('loan')->and(read($this, "loans/{$link['id']}"))->toMatchArray(['direction' => 'lent'])
        ->and(($this->cashNow)())->toBe(50000)->and(($this->counted)())->toBe([0, 0]);
});

it('prepares money that is borrowed, and a loan from before without an account', function () {
    $borrowed = proposed($this, 'save_loan', ['direction' => 'borrowed', 'contact_id' => $this->ahmed['id'], 'amount' => '200', 'account_id' => $this->cash->id, 'title' => 'For the car', 'date' => '2026-12-30', 'notes' => 'No hurry']);
    expect($borrowed['card'])->toMatchArray(['title' => 'Money you borrow', 'sign' => 1, 'note' => 'You owe them this until you pay it back. It does not count as income.'])
        ->and(rows($borrowed['card']))->toBe(['From' => 'Ahmed', 'Into the account' => 'Cash', 'For' => 'For the car', 'Date' => '2026-12-30', 'Notes' => 'No hurry']);
    confirm($this, $borrowed['id'])->assertOk();
    expect(($this->cashNow)())->toBe(120000)->and(($this->counted)())->toBe([0, 0]);

    $old = proposed($this, 'save_loan', ['direction' => 'lent', 'contact_id' => $this->ahmed['id'], 'amount' => '70', 'currency' => 'USD']);
    expect($old['card'])->toMatchArray(['amount' => ['amount' => 7000, 'currency' => 'USD'], 'note' => 'They owe you this until it is paid back. No balance changes now.'])
        ->and(rows($old['card']))->toBe(['To' => 'Ahmed', 'For' => 'Money lent'])
        // No money comes in, so no plus.
        ->and(proposed($this, 'save_loan', ['direction' => 'borrowed', 'contact_id' => $this->ahmed['id'], 'amount' => '70'])['card'])->toMatchArray(['sign' => 0, 'note' => 'You owe them this until you pay it back. No balance changes now.']);
    confirm($this, $old['id'])->assertOk();
    expect(($this->cashNow)())->toBe(120000)->and(transactionsOf($this))->toBe(1)
        // About the money that moved, and none did.
        ->and(toldClaude($this, 'save_loan', ['direction' => 'lent', 'contact_id' => $this->ahmed['id'], 'amount' => '70', 'date' => '2026-12-01'])['code'])->toBe('invalid_input')
        // Dollars out of an account in pounds are not pounds.
        ->and(toldClaude($this, 'save_loan', ['direction' => 'lent', 'contact_id' => $this->ahmed['id'], 'amount' => '70', 'currency' => 'USD', 'account_id' => $this->cash->id])['code'])->toBe('validation_failed');
});

it('says that what is paid back is no income and no spending', function () {
    $lent = ($this->lent)();
    $part = proposed($this, 'settle_due', ['due_id' => $lent['id'], 'account_id' => $this->cash->id, 'amount' => '200']);
    expect($part['card'])->toMatchArray(['title' => 'Payment received', 'sign' => 1, 'amount' => egp(20000), 'note' => 'This money only comes back to you, so it does not count as income.'])
        ->and(rows($part['card']))->toBe(['From' => 'Ahmed', 'For' => 'Money lent', 'Into' => 'Cash', 'Category' => 'Money paid back to me', 'Date' => '2026-12-31', 'Still owed' => egp(30000)]);
    confirm($this, $part['id'])->assertOk();

    $borrowed = made($this, 'loans', ['direction' => 'borrowed', 'contact_id' => $this->ahmed['id'], 'amount' => egp(1000)]);
    $back = proposed($this, 'settle_due', ['due_id' => $borrowed['id'], 'account_id' => $this->cash->id]);
    expect($back['card'])->toMatchArray(['title' => 'Payment made', 'note' => 'You only give back what you borrowed, so it does not count as spending.'])
        ->and(rows($back['card']))->toMatchArray(['To' => 'Ahmed', 'Category' => 'Money I paid back']);
    confirm($this, $back['id'])->assertOk();
    expect(($this->counted)())->toBe([0, 0])->and(($this->cashNow)())->toBe(69000);

    // A category of Claude's choice would make income of it.
    $salary = array_find(read($this, 'categories'), fn (array $one): bool => $one['kind'] === 'income' && $one['is_counted']);
    expect(toldClaude($this, 'settle_due', ['due_id' => $lent['id'], 'account_id' => $this->cash->id, 'category_id' => $salary['id']])['message'])->toContain('neither income nor spending');

    // What a client pays still is one.
    $work = made($this, 'dues', ['contact_id' => $this->ahmed['id'], 'direction' => 'receivable', 'title' => 'Work', 'amount' => egp(700)]);
    $paid = proposed($this, 'settle_due', ['due_id' => $work['id'], 'account_id' => $this->cash->id, 'category_id' => $salary['id']]);
    expect($paid['card']['note'])->toBeNull();

    // Also while loans are switched off: what is there is paid back all the same.
    Features::disable($this->workspace, 'shared_expenses', 'people_ledger');
    $rest = proposed($this, 'settle_due', ['due_id' => $lent['id'], 'account_id' => $this->cash->id]);
    expect($rest['card']['note'])->toContain('does not count as income');
});

it('tells Claude about loans, and who owes what over everything', function () {
    ($this->lent)();
    ($this->lent)(7000, ['title' => 'Taxi']);
    made($this, 'loans', ['direction' => 'borrowed', 'contact_id' => $this->ahmed['id'], 'amount' => egp(1000)]);
    made($this, 'dues', ['contact_id' => $this->ahmed['id'], 'direction' => 'receivable', 'title' => 'Work', 'amount' => egp(3000)]);

    $loans = toldClaude($this, 'list_loans', ['direction' => 'lent']);
    expect(array_map(fn (array $loan): string => $loan['due']['title'], $loans['data']))->toBe(['Taxi', 'Money lent'])
        ->and($loans['data'][0]['transaction'])->toMatchArray(['amount' => '70.00 EGP', 'occurred_on' => '2026-12-31'])
        ->and($loans['meta']['totals']['receivable']['remaining'])->toBe('570.00 EGP');

    $people = toldClaude($this, 'list_loans', ['by_person' => true]);
    expect($people['data'])->toHaveCount(1)->and($people['data'][0]['contact']['name'])->toBe('Ahmed')
        ->and($people['data'][0]['receivable'])->toMatchArray(['remaining_in_base' => '600.00 EGP', 'count' => 3])
        ->and($people['data'][0]['payable']['remaining_in_base'])->toBe('10.00 EGP');

    expect(array_column(toldClaude($this, 'list_dues', ['kind' => 'loan'])['data'], 'kind'))->toBe(['loan', 'loan', 'loan']);
});

it('changes what is owed of a loan, and leaves its money where it is', function () {
    $loan = ($this->lent)();
    $more = proposed($this, 'save_due', ['due_id' => $loan['id'], 'amount' => '600', 'title' => 'With interest']);
    expect($more['card']['note'])->toBe('Only what is owed changes. Money that was recorded in an account for this loan stays as it is.')
        ->and(rows($more['card']))->toBe(['Amount' => [egp(50000), egp(60000)], 'For' => ['Money lent', 'With interest']]);
    confirm($this, $more['id'])->assertOk();
    expect(($this->cashNow)())->toBe(50000)
        ->and(proposed($this, 'save_due', ['due_id' => $loan['id'], 'due_on' => '2027-03-01'])['card']['note'])->toBeNull()
        ->and(proposed($this, 'save_due', ['due_id' => $loan['id'], 'is_cancelled' => true])['card']['note'])->toContain('stays as it is');
});

it('says what a goal loses when the loan or the split that paid for it is taken back', function () {
    Features::enable($this->workspace, 'goals', 'shared_expenses');
    $goal = made($this, 'goals', ['name' => 'Car', 'target' => egp(30000)]);
    $loan = ($this->lent)(50000, ['direction' => 'borrowed']);
    made($this, "goals/{$goal['id']}/contributions", ['amount' => egp(30000), 'transaction_id' => $loan['transaction']['transaction_id']]);
    $cancel = proposed($this, 'delete_record', ['type' => 'loan', 'id' => $loan['id']]);
    expect(rows($cancel['card']))->toMatchArray(['Goal' => 'Car', 'You have saved' => [egp(30000), egp(0)], 'Status' => ['Reached', 'Saving for it']])
        ->and(read($this, "goals/{$goal['id']}")['saved'])->toBe(egp(30000));
    confirm($this, $cancel['id'])->assertOk();
    expect(read($this, "goals/{$goal['id']}")['saved'])->toBe(egp(0));
});

it('cancels a loan with its money', function () {
    $loan = ($this->lent)();
    expect(toldClaude($this, 'delete_record', ['type' => 'due', 'id' => $loan['id']])['message'])->toContain('Use the type `loan`')
        ->and(toldClaude($this, 'remove_transaction', ['transaction_id' => $loan['transaction']['transaction_id'], 'reason' => 'Mistake'])['code'])->toBe('transaction_in_use');

    $cancel = proposed($this, 'delete_record', ['type' => 'loan', 'id' => $loan['id']]);
    expect($cancel['card'])->toMatchArray(['title' => 'Cancel this loan?', 'is_danger' => true, 'button' => 'Cancel the loan', 'done' => 'Cancelled', 'amount' => egp(50000)])
        ->and($cancel['card']['note'])->toContain('as if the money had never moved')
        ->and(rows($cancel['card']))->toBe(['To' => 'Ahmed', 'From the account' => 'Cash', 'For' => 'Money lent', 'Date' => '2026-12-31'])
        ->and(($this->cashNow)())->toBe(50000)->and(read($this, "loans/{$loan['id']}")['due']['status'])->toBe('open');
    confirm($this, $cancel['id'])->assertOk()->assertJsonPath('data.card.link', null);
    expect(($this->cashNow)())->toBe(100000)->and(read($this, "loans/{$loan['id']}")['due']['status'])->toBe('cancelled')
        ->and(toldClaude($this, 'delete_record', ['type' => 'loan', 'id' => $loan['id']])['message'])->toContain('cancelled already');
    // Now it can go from the list too.
    expect(proposed($this, 'delete_record', ['type' => 'due', 'id' => $loan['id']])['card']['note'])->toContain('deleted for good');

    $old = made($this, 'loans', ['direction' => 'borrowed', 'contact_id' => $this->ahmed['id'], 'amount' => egp(1000)]);
    $gone = proposed($this, 'delete_record', ['type' => 'loan', 'id' => $old['id']]);
    expect($gone['card']['note'])->toBe('Nobody owes this any more. No balance changes.')->and(rows($gone['card']))->toBe(['From' => 'Ahmed', 'For' => 'Money borrowed']);

    $paid = ($this->lent)();
    made($this, "dues/{$paid['id']}/settle", ['account_id' => $this->cash->id, 'amount' => egp(100)]);
    expect(toldClaude($this, 'delete_record', ['type' => 'loan', 'id' => $paid['id']])['code'])->toBe('due_has_payments');

    // Nobody can tell then whether money moved, so the card says what becomes of it if it did.
    $left = ($this->lent)();
    Features::disable($this->workspace, 'shared_expenses', 'people_ledger');
    expect(proposed($this, 'delete_record', ['type' => 'due', 'id' => $left['id']])['card']['note'])->toBe('It is deleted for good. Money that was recorded in an account for this loan stays as it is.');
});

it('says that it is owed again when its payment is removed', function () {
    $loan = ($this->lent)();
    $payment = made($this, "dues/{$loan['id']}/settle", ['account_id' => $this->cash->id])['payments'][0];
    $remove = proposed($this, 'remove_transaction', ['transaction_id' => $payment['transaction_id'], 'reason' => 'Mistake']);
    expect($remove['card']['note'])->toBe('It stays in your list, marked as cancelled. What it paid is owed again.');
    confirm($this, $remove['id'])->assertOk();
    expect(read($this, "loans/{$loan['id']}")['due'])->toMatchArray(['status' => 'open', 'remaining' => egp(50000)]);
});

it('asks again when the loan is paid back before the tap', function () {
    $loan = ($this->lent)();
    $all = proposed($this, 'settle_due', ['due_id' => $loan['id'], 'account_id' => $this->cash->id]);
    $cancel = proposed($this, 'delete_record', ['type' => 'loan', 'id' => $loan['id']]);
    made($this, "dues/{$loan['id']}/settle", ['account_id' => $this->cash->id, 'amount' => egp(10000)]);
    confirm($this, $all['id'])->assertApiError(409, 'assistant_action_changed');
    confirm($this, $cancel['id'])->assertApiError(409, 'assistant_action_failed');
    expect(($this->cashNow)())->toBe(60000);
});

it('shows what others see of a loan from a private account, and nothing of the account to them', function () {
    $box = Accounts::make($this->workspace, ['name' => 'Hidden box', 'visibility' => 'private'], 90000, as: $this->owner);
    $action = proposed($this, 'save_loan', ['direction' => 'lent', 'contact_id' => $this->ahmed['id'], 'amount' => '43.21', 'account_id' => $box->id]);
    expect(rows($action['card']))->toMatchArray(['From the account' => 'Hidden box', 'Who sees it' => 'Others here see the person, the amount, what it is for and when it is to be paid back, but not the account'])
        ->and(rows(proposed($this, 'save_loan', ['direction' => 'lent', 'contact_id' => $this->ahmed['id'], 'amount' => '5', 'account_id' => $box->id, 'notes' => 'Keep it quiet'])['card'])['Who sees it'])
        ->toBe('Others here see the person, the amount, what it is for, when it is to be paid back and the notes, but not the account');
    $id = confirm($this, $action['id'])->assertOk()->json('data.card.link.id');
    expect(rows(proposed($this, 'settle_due', ['due_id' => $id, 'account_id' => $box->id])['card']))->toMatchArray(['Who sees it' => 'Others here see the amount, the day and what is left, but not the account']);

    $member = Tenants::member($this->workspace, Role::ADMIN);
    DB::table('ai_consents')->insert(['id' => strtolower((string) str()->ulid()), 'user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $from = count($this->claude->requests);
    $this->claude->calls('list_loans')->says('One.');
    say($this, 'Loans?', $member);
    expect($this->claude->toolResult($from + 1)['data'][0])->toMatchArray(['transaction' => ['is_hidden' => true]]);
    $this->claude->calls('delete_record', ['type' => 'loan', 'id' => $id])->calls('delete_record', ['type' => 'due', 'id' => $id])->says('You cannot.');
    $message = say($this, 'Cancel it', $member);
    expect($message['actions'])->toBe([])->and(json_encode(array_slice($this->claude->requests, $from)))->not->toContain('Hidden box')->not->toContain($this->owner->name);
});

it('offers loans only to who may do it, and only while they are on', function () {
    expect(toolsFor($this))->toContain('list_loans', 'save_loan')
        ->and(toolsFor($this, Role::VIEWER))->toContain('list_loans')->not->toContain('save_loan', 'delete_record');

    $system = array_last($this->claude->requests)['system'][0]['text'];
    expect($system)->toContain('`people_ledger`')->toContain('`shared_expenses`');
    Features::disable($this->workspace, 'shared_expenses', 'people_ledger');
    expect(array_intersect(toolsFor($this), ['list_loans', 'save_loan']))->toBe([]);
});

it('tells Claude which categories are not for ordinary expenses', function () {
    ($this->lent)();
    $this->claude->says('Hello');
    say($this, 'Hi');
    preg_match('/<app_context>\n(.*)\n<\/app_context>/s', array_last($this->claude->requests)['messages'][0]['content'][0]['text'], $found);
    $apart = array_filter(json_decode($found[1], true)['categories'], fn (array $one): bool => $one['only_for_loans_and_shared_costs'] ?? false);
    expect(array_column($apart, 'name'))->toEqualCanonicalizing(['Money lent', 'Money paid back to me', 'Money I paid back', "Put into a gam'eya", "Received from a gam'eya"]);
});

it('has every word of these cards in Arabic', function () {
    api($this)->patchJson('/api/v1/me', ['locale' => 'ar']);
    $loan = ($this->lent)();
    $this->claude->calls('delete_record', ['type' => 'loan', 'id' => $loan['id']]);
    $card = api($this)->withHeader('Accept-Language', 'ar')->postJson('/api/v1/assistant/conversations', ['text' => 'الغيها'])->assertCreated()->json('data.messages.1.actions.0.card');
    expect(json_encode(Arr::only($card, ['title', 'button', 'done', 'note', 'rows']), JSON_UNESCAPED_UNICODE))->toContain('إلغاء هذه السلفة')->not->toContain('assistant::');
});
