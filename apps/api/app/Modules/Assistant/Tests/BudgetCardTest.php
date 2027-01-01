<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/WorkHelpers.php';
require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

beforeEach(function () {
    $this->travelTo('2027-01-10 12:00:00');
    working($this);
    Features::enable($this->workspace, 'budgets');
    [$this->food, $this->rent, $this->fun] = array_map(fn (string $name) => categoryOf($this->workspace, $name), ['Groceries', 'Flat', 'Cinema']);
    $this->way = fn (string $way, array $targets = []) => api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => $way, ...($targets === [] ? [] : ['targets' => $targets])])->assertOk();
    $this->lines = fn (array $card): array => array_map(fn (array $row): array => [$row['label'], $row['was'], $row['value']], $card['rows']);
    $this->status = fn (): array => read($this, 'budgets/status');
    $this->planned = fn (): array => array_map(fn (array $one): array => [$one['category']['name'], $one['amount']['amount']], read($this, 'envelopes')['envelopes']);
});

it('begins limits with the first one, and saves nothing before the tap', function () {
    $action = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->food->id, 'amount' => '3000'], ['category_id' => $this->rent->id, 'amount' => '5000.50', 'rollover' => true, 'alert_at' => [90]]]]);
    expect($action['card'])->toMatchArray(['title' => 'How you plan your spending', 'icon' => 'gauge', 'summary' => 'Groceries + Flat', 'amount' => null, 'link' => null,
        'note' => 'It starts this month, for everybody in the workspace. Earlier months stay as they were, and what you planned before is not deleted.'])
        ->and(($this->lines)($action['card']))->toBe([
            ['How you plan', 'No plan', 'A limit for each category'],
            ['Category', null, 'Groceries'], ['Most to spend in a month', null, egp(300000)],
            ['Category', null, 'Flat'], ['Most to spend in a month', null, egp(500050)], ['What is left stays for the next month', null, 'Yes'], ['Alerts at', null, '90%'],
        ])
        ->and(($this->status)())->toMatchArray(['mode' => 'none', 'budgets' => []]);

    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    $status = ($this->status)();
    expect($status['mode'])->toBe('category_limit')->and(array_column($status['budgets'], 'amount'))->toEqualCanonicalizing([egp(300000), egp(500050)])
        ->and($link)->toBe(['type' => 'budget', 'id' => array_find($status['budgets'], fn (array $one) => $one['budget']['scope_id'] === $this->food->id)['budget']['id']]);

    $change = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->food->id, 'add' => '500.25', 'rollover' => true]]]);
    expect($change['card'])->toMatchArray(['title' => 'Spending limits', 'amount' => egp(350025), 'note' => 'It counts from this month on. Earlier months stay as they were.'])
        ->and(rows($change['card']))->toBe(['Category' => 'Groceries', 'Most to spend in a month' => [egp(300000), egp(350025)], 'What is left stays for the next month' => ['No', 'Yes'], 'Who sees it' => 'Everyone in the workspace']);
    confirm($this, $change['id'])->assertOk();

    $delete = proposed($this, 'delete_record', ['type' => 'budget', 'id' => $link['id']]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this limit?', 'summary' => 'Groceries', 'amount' => egp(350025), 'is_danger' => true, 'note' => 'It ends from this month on. Earlier months stay as they were, and no transaction changes.'])
        ->and(($this->status)()['budgets'])->toHaveCount(2);
    confirm($this, $delete['id'])->assertOk();
    expect(($this->status)()['budgets'])->toHaveCount(1);
});

it('never leaves a plan that is there by accident, and shows what comes back with one', function () {
    ($this->way)('category_limit');
    made($this, 'budgets', ['scope_type' => 'category', 'scope_id' => $this->food->id, 'amount' => egp(300000)]);
    ($this->way)('percentage', ['needs' => 50, 'wants' => 30, 'savings' => 20]);

    $refused = toldClaude($this, 'save_budgets', ['budgets' => [['category_id' => $this->rent->id, 'amount' => '100']]]);
    expect($refused['code'])->toBe('invalid_input')->and($refused['message'])->toContain('Ask the user')->and(($this->status)()['mode'])->toBe('percentage');

    $back = proposed($this, 'save_budgets', ['way' => 'category_limit', 'budgets' => [['category_id' => $this->rent->id, 'amount' => '100']]]);
    expect(($this->lines)($back['card']))->toBe([
        ['How you plan', 'Needs, wants, savings', 'A limit for each category'], ['Category', null, 'Flat'], ['Most to spend in a month', null, egp(10000)],
        ['Back from before', null, 'Groceries'], ['Most to spend in a month', null, egp(300000)],
    ]);
    confirm($this, $back['id'])->assertOk();

    $stop = proposed($this, 'save_budgets', ['way' => 'none']);
    expect($stop['card']['note'])->toStartWith('From this month on there is no plan')->and(rows($stop['card']))->toBe(['How you plan' => ['A limit for each category', 'No plan']]);
});

it('sets the parts of the income, and keeps those that were not named', function () {
    expect(toldClaude($this, 'save_budgets', ['way' => 'percentage'])['message'])->toContain('add up to 100');
    $action = proposed($this, 'save_budgets', ['needs' => 50, 'wants' => 30, 'savings' => 20]);
    expect(rows($action['card']))->toBe(['How you plan' => ['No plan', 'Needs, wants, savings'], 'Needs' => '50%', 'Wants' => '30%', 'Savings' => '20%']);
    confirm($this, $action['id'])->assertOk();

    expect(toldClaude($this, 'save_budgets', ['savings' => 30])['code'])->toBe('validation_failed');
    $change = proposed($this, 'save_budgets', ['savings' => 30, 'wants' => 20]);
    expect(rows($change['card']))->toBe(['Wants' => ['30%', '20%'], 'Savings' => ['20%', '30%'], 'Who sees it' => 'Everyone in the workspace']);
    confirm($this, $change['id'])->assertOk();

    $group = proposed($this, 'save_category', ['category_id' => $this->food->id, 'budget_group' => 'wants']);
    expect(rows($group['card']))->toBe(['Part of the income' => 'Wants']);
    confirm($this, $group['id'])->assertOk();
    Transactions::income($this->workspace, $this->cash, 100000, ['occurred_on' => '2027-01-02']);
    Transactions::expense($this->workspace, $this->cash, 25000, ['occurred_on' => '2027-01-03', 'lines' => [['category_id' => $this->food->id]]]);
    $parts = toldClaude($this, 'list_budgets')['parts_of_the_income'];
    expect($parts['wants'])->toBe(['part' => '20%', 'planned' => '200.00 EGP', 'spent' => '250.00 EGP', 'over_by' => '50.00 EGP'])
        ->and($parts['savings'])->toBe(['part' => '30%', 'planned' => '300.00 EGP', 'put_aside_or_spent' => '0.00 EGP', 'still_to_go' => '300.00 EGP']);
});

it('fills envelopes and moves money between two of them', function () {
    Transactions::income($this->workspace, $this->cash, 1000000, ['occurred_on' => '2027-01-02']);
    $action = proposed($this, 'save_budgets', ['way' => 'envelope', 'budgets' => [['category_id' => $this->food->id, 'amount' => '3000'], ['category_id' => $this->rent->id, 'amount' => '5000']]]);
    expect(($this->lines)($action['card']))->toBe([
        ['How you plan', 'No plan', 'Envelopes'], ['Month', null, 'January 2027'],
        ['Category', null, 'Groceries'], ['In the envelope', null, egp(300000)], ['Category', null, 'Flat'], ['In the envelope', null, egp(500000)], ['Still to share out', null, egp(200000)],
    ]);
    confirm($this, $action['id'])->assertOk();

    $move = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->rent->id, 'take' => '200'], ['category_id' => $this->food->id, 'add' => '200']]]);
    expect($move['card'])->toMatchArray(['title' => 'Money in envelopes', 'note' => 'This is only a plan: no money moves.'])->and(($this->lines)($move['card']))->toBe([
        ['Month', null, 'January 2027'], ['Category', null, 'Flat'], ['In the envelope', egp(500000), egp(480000)], ['Category', null, 'Groceries'], ['In the envelope', egp(300000), egp(320000)], ['Who sees it', null, 'Everyone in the workspace'],
    ]);
    // Somebody fills one meanwhile: the card is shown again, and nothing of theirs is lost.
    api($this)->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => egp(400000)]]])->assertOk();
    confirm($this, $move['id'])->assertApiError(409, 'assistant_action_changed');
    confirm($this, $move['id'])->assertOk();
    expect(($this->planned)())->toEqualCanonicalizing([['Groceries', 420000], ['Flat', 480000]]);

    $much = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->fun->id, 'amount' => '1500']]]);
    expect($much['card'])->toMatchArray(['note' => 'This is more than there is to share out.'])->and(rows($much['card'])['Still to share out'])->toBe([egp(100000), egp(-50000)]);
    confirm($this, $much['id'])->assertOk();
    $back = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->fun->id, 'amount' => '']]]);
    expect(rows($back['card']))->toMatchArray(['Category' => 'Cinema', 'In the envelope' => [egp(150000), null]]);
    confirm($this, $back['id'])->assertOk();
    expect(($this->planned)())->toHaveCount(2);

    expect(toldClaude($this, 'save_budgets', ['budgets' => [['category_id' => $this->food->id, 'take' => '9000']]])['message'])->toContain('more than what was put in')
        ->and(toldClaude($this, 'save_budgets', ['budgets' => [['category_id' => $this->food->id, 'amount' => '4200']]])['message'])->toContain('like that already');
    // The card is about the month it was made in.
    $late = proposed($this, 'save_budgets', ['budgets' => [['category_id' => $this->food->id, 'amount' => '1']]]);
    $this->travelTo('2027-02-01 12:00:00');
    confirm($this, $late['id'])->assertOk();
    expect(array_column(read($this, 'envelopes?month=2027-01')['envelopes'], 'amount'))->toContain(egp(100));
});

it('shows the envelopes that come back with a plan', function () {
    ($this->way)('envelope');
    api($this)->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $this->food->id, 'amount' => egp(400000)]]])->assertOk();
    ($this->way)('none');
    $action = proposed($this, 'save_budgets', ['way' => 'envelope']);
    expect(rows($action['card']))->toBe(['How you plan' => ['No plan', 'Envelopes'], 'Month' => 'January 2027', 'Back from before' => 'Groceries', 'In the envelope' => egp(400000)]);

    // This month's money comes back also for the one that is filled for another month.
    $later = proposed($this, 'save_budgets', ['way' => 'envelope', 'month' => '2027-02', 'budgets' => [['category_id' => $this->food->id, 'amount' => '500']]]);
    expect(($this->lines)($later['card']))->toBe([
        ['How you plan', 'No plan', 'Envelopes'], ['Month', null, 'February 2027'], ['Category', null, 'Groceries'], ['In the envelope', egp(0), egp(50000)], ['Still to share out', null, egp(-50000)],
        ['Month', null, 'January 2027'], ['Back from before', null, 'Groceries'], ['In the envelope', null, egp(400000)],
    ]);
    $now = proposed($this, 'save_budgets', ['way' => 'envelope', 'budgets' => [['category_id' => $this->food->id, 'amount' => '500']]]);
    expect(rows($now['card']))->not->toHaveKey('Back from before')->and(array_count_values(array_column($now['card']['rows'], 'label'))['Month'])->toBe(1);
});

it('limits a project, without changing how the workspace plans', function () {
    $project = projectFor($this);
    $action = proposed($this, 'save_budgets', ['budgets' => [['project_id' => $project['id'], 'amount' => '900', 'starts_on' => '2027-01-01', 'ends_on' => '2027-06-30']]]);
    expect($action['card'])->toMatchArray(['title' => 'Spending limits', 'summary' => 'Website', 'note' => 'This is only a plan: no money moves.'])
        ->and(rows($action['card']))->toBe(['Project' => 'Website', 'Most to spend in all' => egp(90000), 'Starts' => '2027-01-01', 'Ends' => '2027-06-30', 'Who sees it' => 'Everyone in the workspace']);
    $id = confirm($this, $action['id'])->assertOk()->json('data.card.link.id');
    expect(($this->status)()['mode'])->toBe('none')
        ->and(toldClaude($this, 'save_budgets', ['budgets' => [['project_id' => $project['id'], 'amount' => '5']]])['code'])->toBe('budget_exists');

    Transactions::expense($this->workspace, $this->cash, 100000, ['lines' => [['project_id' => $project['id']]]]);
    expect(toldClaude($this, 'list_budgets')['projects'][0])->toMatchArray(['name' => 'Website', 'budget_id' => $id, 'planned' => '900.00 EGP', 'spent' => '1000.00 EGP', 'over_by' => '100.00 EGP', 'used' => '111%', 'for_all_days' => ['from' => '2027-01-01', 'to' => '2027-06-30']]);

    $change = proposed($this, 'save_budgets', ['budgets' => [['budget_id' => $id, 'take' => '100', 'ends_on' => '2027-07-31']]]);
    expect(rows($change['card']))->toBe(['Project' => 'Website', 'Most to spend in all' => [egp(90000), egp(80000)], 'Ends' => ['2027-06-30', '2027-07-31'], 'Who sees it' => 'Everyone in the workspace']);
});

it('tells Claude what is wrong with a plan', function () {
    ($this->way)('category_limit');
    foreach ([[], ['budgets' => []], ['budgets' => ['Food']], ['budgets' => [['amount' => '5']]], ['budgets' => [['category_id' => $this->food->id, 'add' => '5']]], ['way' => 'category_limit'],
        ['budgets' => [['category_id' => $this->food->id, 'amount' => '5'], ['category_id' => $this->food->id, 'amount' => '6']]], ['budgets' => [['category_id' => $this->food->id, 'amount' => '5', 'take' => '1']]],
        ['budgets' => [['category_id' => $this->food->id]]], ['way' => 'envelope', 'needs' => 100], ['budgets' => [['category_id' => $this->food->id, 'amount' => '']]]] as $input) {
        expect(toldClaude($this, 'save_budgets', $input)['code'])->toBeIn(['invalid_input', 'validation_failed']);
    }
    expect(($this->status)()['budgets'])->toBe([]);
});

it('counts for each member what they may see', function () {
    ($this->way)('category_limit');
    made($this, 'budgets', ['scope_type' => 'category', 'scope_id' => $this->food->id, 'amount' => egp(300000)]);
    $private = Accounts::make($this->workspace, ['name' => 'Mine', 'visibility' => 'private', 'currency' => 'EGP'], 100000);
    Transactions::expense($this->workspace, $private, 7700, ['lines' => [['category_id' => $this->food->id]]]);
    Transactions::expense($this->workspace, $this->cash, 1000, ['lines' => [['category_id' => $this->food->id]]]);
    expect(toldClaude($this, 'list_budgets')['categories'][0])->toMatchArray(['name' => 'Groceries', 'category_id' => $this->food->id, 'planned' => '3000.00 EGP', 'spent' => '87.00 EGP', 'left' => '2913.00 EGP', 'used' => '2%']);

    $other = Tenants::member($this->workspace, Role::VIEWER);
    DB::table('ai_consents')->insert(['id' => strtolower((string) Str::ulid()), 'user_id' => $other->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $this->claude->calls('list_budgets', [])->says('Here it is.');
    say($this, 'Show me', $other);
    expect($this->claude->toolResult(count($this->claude->requests) - 1)['categories'][0]['spent'])->toBe('10.00 EGP');
});

it('offers budgets only to who may plan, and only while they are on', function () {
    expect(toolsFor($this))->toContain('list_budgets', 'save_budgets')
        ->and(array_values(array_intersect(toolsFor($this, Role::VIEWER), ['list_budgets', 'save_budgets', 'delete_record'])))->toBe(['list_budgets']);
    $hasGroup = fn (): bool => isset(array_column(array_last($this->claude->requests)['tools'], null, 'name')['save_category']['input_schema']['properties']['budget_group']);
    toolsFor($this);
    expect($hasGroup())->toBeTrue();
    Features::disable($this->workspace, 'budgets');
    expect(array_intersect(toolsFor($this), ['list_budgets', 'save_budgets']))->toBe([])->and($hasGroup())->toBeFalse()
        ->and($this->claude->requests[0]['system'][0]['text'])->toContain('`budgets` and `goals`');
});

it('does not let a member begin a plan for everybody who may only set limits', function () {
    $planner = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Planner', ['assistant.view', 'budgets.view', 'budgets.create']));
    DB::table('ai_consents')->insert(['id' => strtolower((string) Str::ulid()), 'user_id' => $planner->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $ask = function () use ($planner): array {
        $this->claude->calls('save_budgets', ['budgets' => [['category_id' => $this->food->id, 'amount' => '5']]])->says('Here it is.');

        return say($this, 'Set a limit', $planner)['actions'];
    };
    expect($ask())->toBe([])->and($this->claude->toolResult(1)['code'])->toBe('forbidden')->and(($this->status)()['mode'])->toBe('none');
    ($this->way)('category_limit');
    expect($ask())->toHaveCount(1);
});
