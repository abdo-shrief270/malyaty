<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\InsightInstructions;
use App\Modules\Assistant\Support\Instructions;
use App\Modules\Assistant\Support\ModelView;
use App\Modules\Assistant\Support\MonthFacts;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/WorkHelpers.php';

/** What repeats every month, as the API makes it. */
function everyMonth(object $test, string $title, int $amount, string $startsOn, array $data = [], ?User $as = null): string
{
    return api($test, $as)->postJson('/api/v1/scheduled-items', [
        'kind' => 'recurring_expense', 'title' => $title, 'amount' => egp($amount), 'account_id' => $test->cash->id, 'schedule' => ['frequency' => 'monthly', 'starts_on' => $startsOn], ...$data,
    ])->assertCreated()->json('data.id');
}

/** A member who agreed to talk to Claude. */
function talkingMember(object $test, mixed $role = Role::MEMBER): User
{
    $user = Tenants::member($test->workspace, $role);
    DB::table('ai_consents')->insert(['id' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'version' => config('ai.consent_version'), 'agreed_at' => now()]);

    return $user;
}

/** What the tool gave Claude for this member. */
function toldClaudeFor(object $test, User $user, string $tool, array $input = []): array
{
    $test->claude->calls($tool, $input)->says('Here it is.');
    say($test, 'Show me', $user);

    return $test->claude->toolResult(count($test->claude->requests) - 1);
}

// 1,000.00 in cash, a salary of 5,000.00 on the 25th and rent of 400.00 on the 20th.
beforeEach(function () {
    $this->travelTo('2027-01-10 12:00:00');
    chatting($this);
    Features::enable($this->workspace, 'planning', 'calendar');
    $this->rent = everyMonth($this, 'Rent', 40000, '2027-01-20');
    $this->salary = everyMonth($this, 'Salary', 500000, '2027-01-25', ['kind' => 'salary']);
    $this->laptop = ['type' => 'purchase', 'title' => 'Laptop', 'amount' => '3000', 'on' => '2027-03-01'];
});

it('tells what can be spent, why, and whether something fits', function () {
    $told = toldClaude($this, 'look_ahead');
    expect($told)->not->toHaveKey('balance_ahead')
        ->and($told['can_spend'])->toMatchArray([
            'amount' => '600.00 EGP', 'until' => ['on' => '2027-01-25', 'reason' => 'income', 'title' => 'Salary'], 'days' => 15, 'each_day' => '40.00 EGP', 'in_accounts' => '1000.00 EGP', 'taken_off' => '400.00 EGP',
            'taken_off_for' => [['group' => 'bills', 'amount' => '400.00 EGP', 'count' => 1]],
        ])
        ->and($told['can_spend']['next'][0])->toBe(['on' => '2027-01-20', 'title' => 'Rent', 'direction' => 'out', 'amount' => '400.00 EGP', 'group' => 'bills', 'kind' => 'recurring_expense'])
        ->and($told['what_counts'])->toBe(['card_payment' => 'full', 'goals_count' => false])
        ->and(toldClaude($this, 'look_ahead', ['wants_to_spend' => '600'])['can_spend']['after_spending_that'])->toBe(['is_enough' => true, 'left' => '0.00 EGP'])
        ->and(toldClaude($this, 'look_ahead', ['wants_to_spend' => '750.50'])['can_spend']['after_spending_that'])->toBe(['is_not_enough' => true, 'short_by' => '150.50 EGP']);

    Transactions::expense($this->workspace, $this->cash, 70000);
    $short = toldClaude($this, 'look_ahead')['can_spend'];
    expect($short)->toMatchArray(['is_not_enough' => true, 'short_by' => '100.00 EGP', 'each_day' => '0.00 EGP'])->not->toHaveKey('amount');

    // A salary that is due and not confirmed is named and not counted.
    $this->travelTo('2027-01-26 12:00:00');
    expect(toldClaude($this, 'look_ahead')['can_spend']['income_not_confirmed'])->toBe([['on' => '2027-01-25', 'title' => 'Salary', 'direction' => 'in', 'amount' => '5000.00 EGP', 'group' => 'income', 'kind' => 'salary', 'is_late' => true, 'was_planned_for' => '2027-01-25']]);
});

it('tells how the balance goes on, with the lowest day and the one that was asked for', function () {
    $ahead = toldClaude($this, 'look_ahead', ['on' => '2027-06-01'])['balance_ahead'];
    expect($ahead)->toMatchArray([
        'looks_until' => '2027-06-10', 'lowest' => ['on' => '2027-01-20', 'balance' => '600.00 EGP', 'next_income' => ['on' => '2027-01-25', 'title' => 'Salary']],
        'on_that_day' => ['on' => '2027-06-01', 'balance' => '24000.00 EGP'],
    ])->not->toHaveKey('everyday_spending')
        ->and($ahead['months'][0])->toBe(['month' => '2027-01', 'money_in' => '5000.00 EGP', 'money_out' => '400.00 EGP', 'balance_at_its_end' => '5600.00 EGP']);
    everyMonth($this, 'School', 110000, '2027-01-12');
    Transactions::expense($this->workspace, $this->cash, 9200, ['occurred_on' => '2026-12-05']);
    $everyday = toldClaude($this, 'look_ahead', ['with_everyday_spending' => true, 'months' => 1])['balance_ahead'];
    expect($everyday['lowest'])->toMatchArray(['on' => '2027-01-24', 'is_not_enough' => true])->toHaveKey('short_by')
        ->and($everyday['everyday_spending']['per_day'])->toBe('1.00 EGP')->and($everyday['looks_until'])->toBe('2027-02-10');

    foreach (['2026-12-31', '2028-02-01', 'soon'] as $day) {
        expect(toldClaude($this, 'look_ahead', ['on' => $day])['code'])->toBe('invalid_input');
    }
});

it('tells what comes on which day, all in one and without what is recorded', function () {
    $contact = made($this, 'contacts', ['name' => 'Ahmed', 'is_person' => true]);
    made($this, 'dues', ['direction' => 'payable', 'contact_id' => $contact['id'], 'title' => 'Tools', 'amount' => egp(5000), 'due_on' => '2027-01-08']);
    Transactions::expense($this->workspace, $this->cash, 1000, ['description' => 'Coffee']);
    $week = toldClaude($this, 'what_is_coming', ['from' => '2027-01-01']);
    expect($week)->toMatchArray(['from' => '2027-01-10', 'to' => '2027-01-16', 'still_out' => '50.00 EGP', 'still_in' => '0.00 EGP'])
        ->and($week['days'])->toBe([['on' => '2027-01-10', 'coming' => [['title' => 'Tools', 'contact' => 'Ahmed', 'direction' => 'out', 'amount' => '50.00 EGP', 'group' => 'dues', 'kind' => 'other', 'is_late' => true, 'was_planned_for' => '2027-01-08']]]]);
    // Only so far as the API looks.
    $long = toldClaude($this, 'what_is_coming', ['from' => '2027-01-18', 'to' => '2027-12-31']);
    expect($long)->toMatchArray(['to' => '2027-03-20', 'still_out' => '1200.00 EGP'])->and(array_column($long['days'], 'on'))->toBe(['2027-01-20', '2027-01-25', '2027-02-20', '2027-02-25', '2027-03-20']);

    foreach (range(1, 6) as $number) {
        everyMonth($this, "Bill {$number}", 1000 * $number, '2027-01-20');
    }
    $day = toldClaude($this, 'what_is_coming', ['from' => '2027-01-20', 'to' => '2027-01-20'])['days'][0];
    expect($day['coming'])->toHaveCount(5)->and($day['more'])->toBe(2);
    foreach ([['to' => '2027-01-09'], ['from' => 'next week']] as $input) {
        expect(toldClaude($this, 'what_is_coming', $input)['code'])->toBe('invalid_input');
    }
    expect(toldClaude($this, 'what_is_coming', ['to' => 'soon'])['code'])->toBe('invalid_input');
});

it('answers what if at once, far enough ahead, and keeps nothing', function () {
    $told = toldClaude($this, 'what_if', ['changes' => [$this->laptop]]);
    expect($told)->toMatchArray([
        'looks_until' => '2027-04-10',
        'lowest_as_it_is' => ['on' => '2027-01-20', 'balance' => '600.00 EGP', 'next_income' => ['on' => '2027-01-25', 'title' => 'Salary']],
        'difference' => ['lowest' => '0.00 EGP', 'end' => '-3000.00 EGP'],
        'end_of_each_month' => [
            ['month' => '2027-01', 'as_it_is' => '5600.00 EGP', 'with_changes' => '5600.00 EGP'], ['month' => '2027-02', 'as_it_is' => '10200.00 EGP', 'with_changes' => '10200.00 EGP'],
            ['month' => '2027-03', 'as_it_is' => '14800.00 EGP', 'with_changes' => '11800.00 EGP'], ['month' => '2027-04', 'as_it_is' => '14800.00 EGP', 'with_changes' => '11800.00 EGP'],
        ],
    ])->and(read($this, 'scenarios'))->toBe([])->and(transactionsOf($this))->toBe(0);

    // Later than the forecast usually looks, where it would be left out without a word.
    expect(toldClaude($this, 'what_if', ['changes' => [[...$this->laptop, 'on' => '2027-07-15']]]))->toMatchArray(['looks_until' => '2027-09-10', 'difference' => ['lowest' => '0.00 EGP', 'end' => '-3000.00 EGP']])
        ->and(toldClaude($this, 'what_if', ['changes' => [[...$this->laptop, 'on' => '2029-07-15']]])['message'])->toContain('2028-01-10');

    $both = toldClaude($this, 'what_if', ['months' => 1, 'changes' => [
        ['type' => 'leave_out', 'scheduled_id' => $this->salary], ['type' => 'change_item', 'scheduled_id' => $this->rent, 'amount' => '1500', 'from_month' => '2027-01-20'], ['type' => 'purchase', 'title' => 'Shoes', 'amount' => '5', 'on' => '2027-01-02'],
    ]]);
    expect($both['lowest_with_changes'])->toBe(['on' => '2027-01-20', 'balance' => '-500.00 EGP', 'is_not_enough' => true, 'short_by' => '500.00 EGP'])
        ->and(array_column($both['changes'], 'changes_nothing'))->toBe(['Its day is over.']);
    foreach ([['changes' => []], ['changes' => ['x']], ['changes' => [['type' => 'sell']]], ['changes' => [[...$this->laptop, 'amount' => 'much']]], ['changes' => [['type' => 'leave_out']]]] as $input) {
        expect(toldClaude($this, 'what_if', $input))->toHaveKey($input['changes'] === [] ? 'kept' : 'code');
    }
});

it('keeps a scenario after the tap, and changes and deletes it', function () {
    $action = proposed($this, 'save_scenario', ['name' => 'Laptop in March', 'changes' => [$this->laptop, ['type' => 'monthly', 'title' => 'Course', 'amount' => '200', 'on' => '2027-02-01'], ['type' => 'leave_out', 'scheduled_id' => $this->rent]]]);
    expect($action['card'])->toMatchArray(['title' => 'Keep this try', 'icon' => 'flask-conical', 'summary' => 'Laptop in March', 'amount' => null, 'note' => 'This is only a try: nothing is bought or recorded, and no balance changes.', 'link' => null])
        ->and(array_map(fn (array $row): array => [$row['label'], $row['value']], $action['card']['rows']))->toBe([
            ['Name', 'Laptop in March'], ['Buy', 'Laptop'], ['Amount', egp(300000)], ['Date', '2027-03-01'],
            ['New cost each month', 'Course'], ['Amount', egp(20000)], ['First time', '2027-02-01'], ['Stops', 'Rent'], ['Who sees it', 'Only you'],
        ])->and(read($this, 'scenarios'))->toBe([]);
    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('scenario')->and(read($this, "scenarios/{$link['id']}"))->toMatchArray(['name' => 'Laptop in March'])->and(transactionsOf($this))->toBe(0);

    $kept = toldClaude($this, 'what_if')['scenarios'];
    expect($kept)->toHaveCount(1)->and($kept[0])->toMatchArray(['scenario_id' => $link['id'], 'name' => 'Laptop in March', 'difference' => ['lowest' => '400.00 EGP', 'end' => '-2400.00 EGP']])
        ->and($kept[0]['changes'][2])->toBe(['type' => 'leave_out', 'scheduled_id' => $this->rent, 'title' => 'Rent'])
        ->and(toldClaude($this, 'what_if', ['scenario_id' => $link['id']]))->toMatchArray(['name' => 'Laptop in March', 'difference' => ['lowest' => '400.00 EGP', 'end' => '-2400.00 EGP']]);

    $changes = [[...$this->laptop, 'amount' => '2500'], ['type' => 'change_item', 'scheduled_id' => $this->rent, 'amount' => '450', 'from_month' => '2027-02'], ['type' => 'monthly', 'title' => 'Course', 'amount' => '200', 'on' => '2027-02-01']];
    $change = proposed($this, 'save_scenario', ['scenario_id' => $link['id'], 'changes' => $changes]);
    expect($change['card']['title'])->toBe('Change what you tried')->and(array_map(fn (array $row): array => array_values($row), $change['card']['rows']))->toBe([
        ['Buy', 'text', 'Laptop', null], ['Amount', 'money', egp(250000), egp(300000)],
        ['Changes', 'text', 'Rent', null], ['Amount', 'money', egp(45000), null], ['From', 'text', 'February 2027', null], ['Stops', 'text', null, 'Rent'],
    ]);
    confirm($this, $change['id'])->assertOk();
    expect(toldClaude($this, 'save_scenario', ['scenario_id' => $link['id'], 'changes' => $changes])['code'])->toBe('invalid_input')
        ->and(toldClaude($this, 'save_scenario', ['name' => 'Empty'])['code'])->toBe('invalid_input');

    // What it changes is stopped for good meanwhile.
    api($this)->deleteJson("/api/v1/scheduled-items/{$this->rent}")->assertNoContent();
    expect(toldClaude($this, 'what_if', ['scenario_id' => $link['id']])['changes'][1]['changes_nothing'])->toBe('What it changes is not there any more.');
    $delete = proposed($this, 'delete_record', ['type' => 'scenario', 'id' => $link['id']]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this try?', 'button' => 'Delete', 'is_danger' => true, 'note' => 'Only the try goes away. Your money and what repeats stay as they are.'])
        ->and(rows($delete['card']))->toMatchArray(['Name' => 'Laptop in March', 'Changes' => 'Something that is gone', 'New cost each month' => 'Course'])
        ->and(read($this, 'scenarios'))->toHaveCount(1);
    confirm($this, $delete['id'])->assertOk();
    expect(read($this, 'scenarios'))->toBe([]);
});

it('looks at scenarios as far as the latest of them, and never refuses one that is further away', function () {
    foreach (['2027-06-15' => 'Trip', '2029-01-01' => 'House'] as $day => $name) {
        made($this, 'scenarios', ['name' => $name, 'adjustments' => [['type' => 'purchase', 'on' => $day, 'amount' => egp(100)]]]);
    }
    $told = toldClaude($this, 'what_if');
    expect($told['months'])->toBe(12)->and(array_column($told['scenarios'], 'difference'))->toBe([['lowest' => '0.00 EGP', 'end' => '0.00 EGP'], ['lowest' => '0.00 EGP', 'end' => '-1.00 EGP']]);
    $house = $told['scenarios'][0];
    expect($house)->toMatchArray(['name' => 'House'])->and(toldClaude($this, 'what_if', ['scenario_id' => $house['scenario_id']])['looks_until'])->toBe('2028-01-10');
});

it('changes what counts for everybody, on a card of its own', function () {
    $action = proposed($this, 'change_settings', ['card_payment' => 'minimum', 'goals_count' => true]);
    expect($action['card'])->toMatchArray(['title' => 'What counts in "You can spend"', 'icon' => 'trending-up', 'note' => 'This is for everybody in the workspace. It changes what the app says you can spend, not your money.'])
        ->and(rows($action['card']))->toBe(['Credit cards' => ['All of what is due', 'The least you have to pay'], 'Count my goals' => ['No', 'Yes']])
        ->and(read($this, 'forecast/settings')['with_goals'])->toBeFalse();
    confirm($this, $action['id'])->assertOk();
    expect(read($this, 'forecast/settings'))->toMatchArray(['card_payment' => 'minimum', 'with_goals' => true])
        ->and(rows(proposed($this, 'change_settings', ['goals_count' => false])['card']))->toBe(['Credit cards' => 'The least you have to pay', 'Count my goals' => ['Yes', 'No']])
        ->and(toldClaude($this, 'change_settings', ['goals_count' => true])['code'])->toBe('invalid_input')
        ->and(toldClaude($this, 'change_settings', ['goals_count' => false, 'name' => 'Studio'])['code'])->toBe('invalid_input');
});

it('shows nothing of somebody else\'s', function () {
    $mona = talkingMember($this);
    $secret = Accounts::make($this->workspace, ['name' => 'Hidden', 'visibility' => 'private', 'currency' => 'EGP'], 7777700, as: $mona);
    $item = everyMonth($this, 'Hidden rent', 4321, '2027-01-12', ['account_id' => $secret->id], $mona);
    $scenario = api($this, $mona)->postJson('/api/v1/scenarios', ['name' => 'Hidden plan', 'adjustments' => [['type' => 'leave_out', 'item_id' => $item]]])->assertCreated()->json('data.id');

    expect(toldClaudeFor($this, $mona, 'look_ahead')['can_spend']['in_accounts'])->toBe('78777.00 EGP')
        ->and(toldClaudeFor($this, $mona, 'what_if')['scenarios'][0]['name'])->toBe('Hidden plan');
    foreach ([['look_ahead', ['months' => 12]], ['what_is_coming', ['to' => '2027-03-01']], ['what_if', []], ['what_if', ['scenario_id' => $scenario]], ['what_if', ['changes' => [['type' => 'leave_out', 'scheduled_id' => $item]]]],
        ['what_if', ['changes' => [['type' => 'change_item', 'scheduled_id' => $item, 'amount' => '1', 'from_month' => '2027-02']]]], ['save_scenario', ['scenario_id' => $scenario, 'name' => 'Mine']],
        ['save_scenario', ['name' => 'Mine', 'changes' => [['type' => 'leave_out', 'scheduled_id' => $item]]]], ['delete_record', ['type' => 'scenario', 'id' => $scenario]]] as [$tool, $input]) {
        expect(json_encode(toldClaude($this, $tool, $input)))->not->toContain('Hidden')->not->toContain('77777')->not->toContain('43.21');
    }
    expect(toldClaude($this, 'look_ahead')['can_spend']['in_accounts'])->toBe('1000.00 EGP');
});

it('offers each tool with its feature, to who may', function () {
    $mine = fn (array $tools): array => array_values(array_intersect($tools, ['look_ahead', 'what_is_coming', 'what_if', 'save_scenario']));
    $fields = fn (): array => array_keys(array_column(array_last($this->claude->requests)['tools'], null, 'name')['change_settings']['input_schema']['properties'] ?? []);
    expect($mine(toolsFor($this)))->toBe(['look_ahead', 'what_is_coming', 'what_if', 'save_scenario'])->and($fields())->toContain('card_payment', 'goals_count')
        ->and($mine(toolsFor($this, Role::VIEWER)))->toBe(['look_ahead', 'what_is_coming', 'what_if']);
    // The numbers stand on the balances.
    $blind = talkingMember($this, Tenants::role($this->workspace, 'No balances', ['assistant.view', 'forecast.view', 'forecast.manage', 'planning.view', 'planning.create', 'calendar.view']));
    $this->claude->says('Hello');
    say($this, 'Hi', $blind);
    expect(array_column(array_last($this->claude->requests)['tools'], 'name'))->toContain('what_is_coming', 'change_settings')->not->toContain('look_ahead', 'what_if', 'save_scenario');

    Features::disable($this->workspace, 'planning');
    expect($mine(toolsFor($this)))->toBe(['look_ahead', 'what_is_coming']);
    Features::disable($this->workspace, 'forecast');
    expect($mine(toolsFor($this)))->toBe(['what_is_coming'])->and($fields())->not->toContain('card_payment')->not->toContain('goals_count');
    Features::disable($this->workspace, 'calendar');
    expect($mine(toolsFor($this)))->toBe([])
        ->and(Instructions::SYSTEM)->toContain('`forecast`, `calendar` and `planning`')->toContain('never ask for it, and you cannot make it');
});

it('tells in a month that is not over what can still be spent', function () {
    $facts = fn (string $month = '2027-01', ?User $as = null): array => app(ModelView::class)->of(Tenants::within($this->workspace, fn () => app(MonthFacts::class)->of(InnerApi::for($as ?? $this->owner, $this->workspace), $month), $as ?? $this->owner));
    expect($facts()['can_spend'])->toBe(['amount' => '600.00 EGP', 'each_day' => '40.00 EGP', 'until' => '2027-01-25', 'days' => 15, 'next_income' => ['title' => 'Salary'], 'in_accounts_now' => '1000.00 EGP', 'to_be_paid_until_then' => '400.00 EGP'])
        ->and($facts('2026-12'))->not->toHaveKey('can_spend')
        ->and(InsightInstructions::SYSTEM)->toContain('`can_spend`');
    Transactions::expense($this->workspace, $this->cash, 70000);
    expect($facts()['can_spend'])->toMatchArray(['short_by' => '100.00 EGP'])->not->toHaveKeys(['amount', 'each_day']);
    $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, 'No balances', ['forecast.view', 'reports.view', 'transactions.view']));
    expect($facts(as: $blind))->not->toHaveKey('can_spend');
    Features::disable($this->workspace, 'planning', 'forecast');
    expect($facts())->not->toHaveKey('can_spend');
});
