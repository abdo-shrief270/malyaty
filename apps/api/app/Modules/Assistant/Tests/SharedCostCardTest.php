<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\MonthFacts;
use App\Modules\Budgets\Jobs\CheckBudgets;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
    chatting($this);
    Features::enable($this->workspace, 'people_ledger', 'shared_expenses');
    [$this->ahmed, $this->mona] = array_map(fn (string $name): string => made($this, 'contacts', ['name' => $name, 'is_person' => true])['id'], ['Ahmed', 'Mona']);
    $this->food = made($this, 'categories', ['name' => 'Eating out', 'kind' => 'expense']);
    $this->cashNow = fn (): int => Tenants::within($this->workspace, fn () => Account::query()->findOrFail($this->cash->id)->current_balance->amount);
    $this->spent = fn (): int => api($this)->getJson('/api/v1/reports/by-category?type=expense&from=2026-12-01&to=2026-12-31')->assertOk()->json('data.total.amount');
    $this->split = fn (array $data = []): array => made($this, 'shared-expenses', ['title' => 'Dinner', 'split_method' => 'equal', 'shares' => [[], ['contact_id' => $this->ahmed]], ...(isset($data['transaction_id']) ? [] : ['account_id' => $this->cash->id, 'amount' => egp(10000)]), ...$data]);
    // Every line in its order, because some labels are there more than once.
    $this->lines = fn (array $card): array => array_map(fn (array $row): array => $row['was'] === null ? [$row['label'], $row['value']] : [$row['label'], $row['was'], $row['value']], $card['rows']);
});

it('prepares a new expense that is shared, saves nothing, and saves it on the tap', function () {
    Features::enable($this->workspace, 'budgets');
    Queue::fake([CheckBudgets::class]);
    $action = proposed($this, 'split_expense', [
        'account_id' => $this->cash->id, 'amount' => '100', 'title' => 'Dinner', 'category_id' => $this->food['id'], 'group_label' => 'Dahab', 'due_on' => '2027-01-10',
        'shares' => [[], ['contact_id' => $this->ahmed], ['contact_id' => $this->mona]],
    ]);
    expect($action['card'])->toMatchArray(['title' => 'Shared cost', 'icon' => 'split', 'summary' => 'Dinner', 'amount' => egp(10000), 'sign' => 0, 'is_danger' => false, 'link' => null, 'note' => 'Only your part counts as your spending. What the others pay back is no income.'])
        ->and(($this->lines)($action['card']))->toBe([
            ['For', 'Dinner'], ['From', 'Cash'], ['Category', 'Eating out'], ['Date', '2026-12-31'], ['Your part', egp(3334)],
            ['Owes you', 'Ahmed'], ['Their part', egp(3333)], ['Owes you', 'Mona'], ['Their part', egp(3333)], ['To be paid back by', '2027-01-10'], ['Belongs to', 'Dahab'],
        ])
        ->and(transactionsOf($this))->toBe(0)->and(read($this, 'dues'))->toBe([])->and(read($this, 'shared-expenses'))->toBe([])->and(($this->cashNow)())->toBe(100000);
    Queue::assertNothingPushed();

    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('shared_expense')->and(read($this, "shared-expenses/{$link['id']}"))->toMatchArray(['own_part' => egp(3334), 'group_label' => 'Dahab'])
        ->and(($this->cashNow)())->toBe(90000)->and(($this->spent)())->toBe(3334)->and(read($this, 'dues'))->toHaveCount(2);
});

it('gives the share that was left open what is left', function (?string $method, array $shares, array $parts) {
    $ids = ['ahmed' => $this->ahmed, 'mona' => $this->mona];
    $action = proposed($this, 'split_expense', ['account_id' => $this->cash->id, 'amount' => '100', 'title' => 'Dinner', 'split_method' => $method,
        'shares' => array_map(fn (array $share): array => isset($share['contact_id']) ? [...$share, 'contact_id' => $ids[$share['contact_id']]] : $share, $shares)]);
    expect(array_column(array_filter(($this->lines)($action['card']), fn (array $line): bool => str_ends_with($line[0], 'part')), 1))->toBe(array_map(egp(...), $parts));
    confirm($this, $action['id'])->assertOk();
})->with([
    'the user, by amount' => ['exact', [[], ['contact_id' => 'ahmed', 'amount' => '30.50'], ['contact_id' => 'mona', 'amount' => '20']], [4950, 3050, 2000]],
    'somebody else, by amount' => ['exact', [['amount' => 0], ['contact_id' => 'ahmed', 'amount' => '30.50'], ['contact_id' => 'mona']], [0, 3050, 6950]],
    'nobody, by amount' => ['exact', [['contact_id' => 'ahmed', 'amount' => '60'], ['contact_id' => 'mona', 'amount' => '40']], [0, 6000, 4000]],
    'the user, by percent' => ['percent', [[], ['contact_id' => 'ahmed', 'percent' => '33.33'], ['contact_id' => 'mona', 'percent' => '16.5%']], [5017, 3333, 1650]],
    'nobody, by percent' => ['percent', [['percent' => 50], ['contact_id' => 'ahmed', 'percent' => '50']], [5000, 5000]],
    'by amount, which only the shares say' => [null, [[], ['contact_id' => 'ahmed', 'amount' => '30']], [7000, 3000]],
    'by percent, which only the shares say' => [null, [['percent' => '75'], ['contact_id' => 'ahmed']], [7500, 2500]],
]);

it('tells Claude what is wrong with shares', function (array $input, string $says) {
    $input = json_decode(str_replace(['AHMED', 'MONA'], [$this->ahmed, $this->mona], json_encode($input)), true);
    $told = toldClaude($this, 'split_expense', ['account_id' => $this->cash->id, 'amount' => '100', 'title' => 'Dinner', ...$input]);
    expect(json_encode($told))->toContain($says)->and(transactionsOf($this))->toBe(0);
})->with([
    'none' => [[], '`shares` is missing'],
    'more than the whole' => [['split_method' => 'exact', 'shares' => [[], ['contact_id' => 'AHMED', 'amount' => '100.01']]], 'more than the whole'],
    'two that are open' => [['split_method' => 'percent', 'shares' => [[], ['contact_id' => 'AHMED'], ['contact_id' => 'MONA', 'percent' => '20']]], 'Only one share'],
    'no number' => [['split_method' => 'percent', 'shares' => [[], ['contact_id' => 'AHMED', 'percent' => 'half']]], 'at most two decimals'],
    'a sum that is not the whole' => [['split_method' => 'exact', 'shares' => [['amount' => '10'], ['contact_id' => 'AHMED', 'amount' => '20']]], 'have to add up'],
    'nothing for somebody' => [['split_method' => 'exact', 'shares' => [['amount' => '100'], ['contact_id' => 'AHMED']]], 'comes to nothing'],
    'amounts and percentages' => [['shares' => [['amount' => '70'], ['contact_id' => 'AHMED', 'percent' => '30']]], 'not both'],
    'amounts and percentages, with a method' => [['split_method' => 'exact', 'shares' => [['amount' => '70'], ['contact_id' => 'AHMED', 'percent' => '30']]], 'not both'],
    'equal parts with an amount' => [['split_method' => 'equal', 'shares' => [[], ['contact_id' => 'AHMED', 'amount' => '30']]], 'does not go with'],
    'by percent with an amount' => [['split_method' => 'percent', 'shares' => [[], ['contact_id' => 'AHMED', 'amount' => '30']]], 'does not go with'],
    'the user alone' => [['shares' => [[]]], 'at least one person'],
    'the same person twice' => [['shares' => [['contact_id' => 'AHMED'], ['contact_id' => 'AHMED']]], 'in the list already'],
]);

it('splits an expense that is recorded, and only once', function () {
    $expense = made($this, 'transactions', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => egp(10000), 'description' => 'Pizza', 'occurred_on' => '2026-12-20', 'lines' => [['category_id' => $this->food['id']]]]);
    $action = proposed($this, 'split_expense', ['transaction_id' => $expense['id'], 'shares' => [[], ['contact_id' => $this->ahmed]]]);
    expect(($this->lines)($action['card']))->toBe([['For', 'Pizza'], ['From', 'Cash'], ['Category', 'Eating out'], ['Date', '2026-12-20'], ['Your part', egp(5000)], ['Owes you', 'Ahmed'], ['Their part', egp(5000)]])
        ->and(($this->spent)())->toBe(10000);

    $fun = made($this, 'categories', ['name' => 'Fun', 'kind' => 'expense']);
    $other = proposed($this, 'split_expense', ['transaction_id' => $expense['id'], 'title' => 'Our evening', 'category_id' => $fun['id'], 'shares' => [[], ['contact_id' => $this->mona]]]);
    expect(array_slice(($this->lines)($other['card']), 0, 4))->toBe([['For', 'Our evening'], ['What', 'Pizza'], ['From', 'Cash'], ['Category', 'Eating out', 'Fun']]);

    confirm($this, $action['id'])->assertOk();
    confirm($this, $other['id'])->assertApiError(409, 'assistant_action_failed');
    expect(($this->spent)())->toBe(5000)->and(transactionsOf($this))->toBe(1)->and(read($this, 'dues'))->toHaveCount(1);

    // What is split is changed as that, and a loan is no cost.
    expect(toldClaude($this, 'change_transaction', ['transaction_id' => $expense['id'], 'category_id' => $fun['id']])['message'])->toContain('`split_expense`')
        ->and(toldClaude($this, 'change_transaction', ['transaction_id' => $expense['id'], 'amount' => '90'])['message'])->toContain('until the split is removed')
        ->and(proposed($this, 'change_transaction', ['transaction_id' => $expense['id'], 'date' => '2026-12-21'])['card']['title'])->toBe('Change this expense');
    $loan = made($this, 'loans', ['direction' => 'lent', 'contact_id' => $this->ahmed, 'amount' => egp(100), 'account_id' => $this->cash->id]);
    expect(toldClaude($this, 'split_expense', ['transaction_id' => $loan['transaction']['transaction_id'], 'shares' => [[], ['contact_id' => $this->mona]]])['code'])->toBe('expense_is_not_spending');
});

it('changes a split', function () {
    $split = ($this->split)(['shares' => [[], ['contact_id' => $this->ahmed]], 'category_id' => $this->food['id'], 'due_on' => '2027-01-10']);
    $action = proposed($this, 'split_expense', ['shared_expense_id' => $split['id'], 'title' => 'Lunch', 'due_on' => '', 'group_label' => 'Dahab', 'split_method' => 'exact', 'shares' => [[], ['contact_id' => $this->mona, 'amount' => '20']]]);
    expect($action['card'])->toMatchArray(['title' => 'Change how it is shared', 'summary' => 'Lunch', 'amount' => egp(10000)])
        ->and(($this->lines)($action['card']))->toBe([
            ['For', 'Dinner', 'Lunch'], ['How it is shared', 'Equally', 'By amount'], ['Your part', egp(5000), egp(8000)],
            ['Owes you', 'Mona'], ['Their part', egp(2000)], ['Owes nothing any more', 'Ahmed'], ['To be paid back by', '2027-01-10', null], ['Belongs to', 'Dahab'],
        ])
        ->and(($this->spent)())->toBe(5000);
    confirm($this, $action['id'])->assertOk();
    expect(($this->spent)())->toBe(8000);

    // By amount stays by amount when nobody says another way.
    $more = proposed($this, 'split_expense', ['shared_expense_id' => $split['id'], 'shares' => [[], ['contact_id' => $this->mona, 'amount' => '45']]]);
    expect(($this->lines)($more['card']))->toBe([['Your part', egp(8000), egp(5500)], ['Owes you', 'Mona'], ['Their part', egp(2000), egp(4500)]])
        ->and(toldClaude($this, 'split_expense', ['shared_expense_id' => $split['id'], 'title' => 'Lunch'])['message'])->toContain('Nothing would change');
    // And what is passed says another way without the word for it.
    $percent = proposed($this, 'split_expense', ['shared_expense_id' => $split['id'], 'shares' => [[], ['contact_id' => $this->mona, 'percent' => '45']]]);
    expect(($this->lines)($percent['card']))->toBe([['How it is shared', 'By amount', 'By percent'], ['Your part', egp(8000), egp(5500)], ['Owes you', 'Mona'], ['Their part', egp(2000), egp(4500)]]);
});

it('removes a split, or the expense too', function () {
    $split = ($this->split)(['category_id' => $this->food['id']]);
    $remove = proposed($this, 'delete_record', ['type' => 'shared_expense', 'id' => $split['id']]);
    expect($remove['card'])->toMatchArray(['title' => 'Remove the split?', 'button' => 'Remove the split', 'done' => 'Removed', 'is_danger' => true, 'note' => 'Nobody owes you a part of it any more, and all of it counts as your own spending.'])
        ->and(($this->lines)($remove['card']))->toBe([['For', 'Dinner'], ['From', 'Cash'], ['Date', '2026-12-31'], ['Your part', egp(5000), egp(10000)], ['Owes nothing any more', 'Ahmed']])
        ->and(($this->spent)())->toBe(5000);
    $both = proposed($this, 'delete_record', ['type' => 'shared_expense', 'id' => $split['id'], 'with_expense' => true]);
    expect($both['card'])->toMatchArray(['title' => 'Remove the split and the expense?', 'button' => 'Remove'])->and($both['card']['note'])->toContain('the money is back in the account')
        ->and(($this->cashNow)())->toBe(90000);

    confirm($this, $remove['id'])->assertOk();
    expect(($this->spent)())->toBe(10000)->and(($this->cashNow)())->toBe(90000)->and(read($this, 'dues')[0]['status'])->toBe('cancelled');
    $again = ($this->split)();
    confirm($this, proposed($this, 'delete_record', ['type' => 'shared_expense', 'id' => $again['id'], 'with_expense' => true])['id'])->assertOk();
    expect(($this->spent)())->toBe(10000)->and(($this->cashNow)())->toBe(90000);
});

it('notes that somebody paid their part, which is no income', function () {
    $split = ($this->split)();
    $due = toldClaude($this, 'list_shared_expenses', ['contact_id' => $this->ahmed])['data'][0]['shares'][1]['due']['id'];
    // A card that was there before the payment does not take the debt away any more.
    $remove = proposed($this, 'delete_record', ['type' => 'shared_expense', 'id' => $split['id']]);
    $paid = proposed($this, 'settle_due', ['due_id' => $due, 'account_id' => $this->cash->id]);
    expect($paid['card']['note'])->toBe('This money only comes back to you, so it does not count as income.')->and(rows($paid['card']))->toMatchArray(['From' => 'Ahmed', 'For' => 'Dinner', 'Category' => 'Money paid back to me']);
    confirm($this, $paid['id'])->assertOk();
    expect(api($this)->getJson('/api/v1/reports/by-category?type=income&from=2026-12-01&to=2026-12-31')->json('data.total.amount'))->toBe(0)
        ->and(read($this, "shared-expenses/{$split['id']}")['status'])->toBe('settled')
        ->and(toldClaude($this, 'save_due', ['due_id' => $due, 'amount' => '5'])['code'])->toBe('due_has_origin');
    confirm($this, $remove['id'])->assertApiError(409, 'assistant_action_failed');
});

it('tells Claude about shared expenses with the sums it may not work out', function () {
    ($this->split)(['group_label' => 'Dahab']);
    ($this->split)(['group_label' => 'Dahab', 'title' => 'Fuel', 'shares' => [[], ['contact_id' => $this->ahmed], ['contact_id' => $this->mona], ['contact_id' => made($this, 'contacts', ['name' => 'Ali', 'is_person' => true])['id']]]]);
    $other = ($this->split)(['title' => 'Cinema']);
    made($this, "dues/{$other['shares'][1]['due']['id']}/settle", ['account_id' => $this->cash->id]);

    $trip = toldClaude($this, 'list_shared_expenses', ['group_label' => 'Dahab']);
    expect(array_column($trip['data'], 'title'))->toBe(['Fuel', 'Dinner'])
        ->and($trip['totals'])->toHaveCount(1)
        ->and($trip['totals'][0])->toMatchArray(['total' => '200.00 EGP', 'own_part' => '75.00 EGP', 'others_part' => '125.00 EGP', 'still_owed' => '125.00 EGP'])
        ->and(array_map(fn (array $one): array => [$one['contact']['name'], $one['part'], $one['still_owed']], $trip['totals'][0]['by_person']))
        ->toBe([['Ahmed', '75.00 EGP', '75.00 EGP'], ['Mona', '25.00 EGP', '25.00 EGP'], ['Ali', '25.00 EGP', '25.00 EGP']]);
    expect(array_column(toldClaude($this, 'list_shared_expenses', ['status' => 'settled', 'from' => '2026-12-31', 'to' => '2026-12-31'])['data'], 'title'))->toBe(['Cinema'])
        ->and(toldClaude($this, 'list_shared_expenses', ['transaction_id' => $other['transaction']['id']]))->not->toHaveKey('totals');
});

it('keeps a split of a private account from the others, and says what they see', function () {
    $box = Accounts::make($this->workspace, ['name' => 'Hidden box', 'visibility' => 'private'], 90000, as: $this->owner);
    $action = proposed($this, 'split_expense', ['account_id' => $box->id, 'amount' => '77.70', 'title' => 'Surprise', 'shares' => [[], ['contact_id' => $this->ahmed]]]);
    expect(rows($action['card']))->toMatchArray(['Who sees it' => 'Others here see the person, the amount, what it is for and when it is to be paid back, but not the account']);
    $id = confirm($this, $action['id'])->assertOk()->json('data.card.link.id');
    $transactionId = read($this, "shared-expenses/{$id}")['transaction']['id'];

    $member = Tenants::member($this->workspace, Role::ADMIN);
    DB::table('ai_consents')->insert(['id' => strtolower((string) str()->ulid()), 'user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $from = count($this->claude->requests);
    $this->claude->calls('list_shared_expenses')->calls('split_expense', ['shared_expense_id' => $id, 'title' => 'Mine'])->calls('split_expense', ['transaction_id' => $transactionId, 'shares' => [[], ['contact_id' => $this->mona]]])
        ->calls('delete_record', ['type' => 'shared_expense', 'id' => $id])->says('Nothing there.');
    expect(say($this, 'Shared?', $member)['actions'])->toBe([])
        ->and($this->claude->toolResult($from + 1)['data'] ?? [])->toBe([]);
    foreach ([2, 3, 4] as $call) {
        expect($this->claude->toolResult($from + $call)['code'])->toBe('not_found');
    }
    expect(json_encode(array_slice($this->claude->requests, $from)))->not->toContain('Hidden box')->not->toContain('77.70')->not->toContain('Surprise');
});

it('does not show the others what a private expense is called, only the title that was given for them', function () {
    $box = Accounts::make($this->workspace, ['name' => 'Hidden box', 'visibility' => 'private'], 90000, as: $this->owner);
    $expense = made($this, 'transactions', ['type' => 'expense', 'account_id' => $box->id, 'amount' => egp(8000), 'description' => 'Ring for Mona', 'occurred_on' => '2026-12-20', 'lines' => [['category_id' => $this->food['id']]]]);
    $shares = [[], ['contact_id' => $this->ahmed]];
    expect(toldClaude($this, 'split_expense', ['transaction_id' => $expense['id'], 'shares' => $shares]))->toMatchArray(['code' => 'invalid_input'])
        ->and(toldClaude($this, 'split_expense', ['transaction_id' => $expense['id'], 'shares' => $shares, 'title' => ''])['message'])->toContain('`title`')->toContain('private');

    $action = proposed($this, 'split_expense', ['transaction_id' => $expense['id'], 'shares' => $shares, 'title' => 'A present']);
    expect(rows($action['card']))->toMatchArray(['For' => 'A present', 'What' => 'Ring for Mona', 'Who sees it' => 'Others here see the person, the amount, what it is for and when it is to be paid back, but not the account']);
    confirm($this, $action['id'])->assertOk();
    $member = Tenants::member($this->workspace, Role::ADMIN);
    $seen = api($this, $member)->getJson('/api/v1/dues')->assertOk();
    expect($seen->json('data.0.title'))->toBe('A present')->and($seen->content())->not->toContain('Ring');
});

it('attaches the photo of the bill, and that of a transfer to the loan', function () {
    Storage::fake('local');
    $this->claude->callsAll([
        ['split_expense', ['account_id' => $this->cash->id, 'amount' => '100', 'title' => 'Dinner', 'shares' => [[], ['contact_id' => $this->ahmed]], 'attach_photo' => true]],
        ['save_loan', ['direction' => 'lent', 'contact_id' => $this->mona, 'amount' => '10', 'account_id' => $this->cash->id, 'attach_photo' => true]],
    ]);
    $actions = api($this)->post('/api/v1/assistant/conversations', ['photo' => UploadedFile::fake()->image('bill.jpg', 40, 20)], ['Accept' => 'application/json'])->assertCreated()->json('data.messages.1.actions');
    expect($actions)->toHaveCount(2);
    foreach ($actions as $action) {
        expect(rows($action['card'])['Photo'])->toBe('Attached');
        confirm($this, $action['id'])->assertOk();
    }
    expect(array_map(fn (array $one): int => count($one['attachments']), read($this, 'transactions')))->toBe([1, 1]);
});

it('tells the look at a month what is a loan or a shared expense among what is owed', function () {
    ($this->split)(['due_on' => '2027-01-02']);
    made($this, 'loans', ['direction' => 'borrowed', 'contact_id' => $this->mona, 'amount' => egp(700), 'account_id' => $this->cash->id, 'due_on' => '2027-01-03']);
    made($this, 'dues', ['contact_id' => $this->mona, 'direction' => 'receivable', 'title' => 'Work', 'amount' => egp(300), 'due_on' => '2027-01-04']);

    $facts = Tenants::within($this->workspace, fn (): array => app(MonthFacts::class)->of(InnerApi::for($this->owner, $this->workspace), '2026-12'), as: $this->owner);
    expect(array_map(fn (array $due): array => [$due['contact'], $due['owed'], $due['kind'] ?? null], $facts['owed']['next']))
        ->toBe([['Ahmed', 'to_the_user', 'shared_expense'], ['Mona', 'by_the_user', 'loan'], ['Mona', 'to_the_user', null]])
        ->and($facts['spending']['total'])->toBe(egp(5000))->and($facts['income']['total'])->toBe(egp(0));
});

it('offers shared expenses only to who may do it, and only while they are on', function () {
    $tools = ['list_shared_expenses', 'split_expense'];
    expect(toolsFor($this))->toContain(...$tools)
        ->and(toolsFor($this, Role::VIEWER))->toContain('list_shared_expenses')->not->toContain('split_expense');
    Features::disable($this->workspace, 'shared_expenses');
    expect(array_intersect(toolsFor($this), $tools))->toBe([])->and(toolsFor($this))->toContain('save_loan');
});
