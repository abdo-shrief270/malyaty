<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Goals\Events\GoalReached;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2027-01-10 12:00:00');
    working($this);
    Features::enable($this->workspace, 'goals');
    $this->savings = Accounts::make($this->workspace, ['name' => 'Savings', 'type' => 'bank', 'currency' => 'EGP']);
    $this->goal = fn (array $data = []): array => made($this, 'goals', ['name' => 'Car', 'target' => egp(1000000), ...$data]);
    $this->put = fn (array $goal, int $amount, array $data = []): array => made($this, "goals/{$goal['id']}/contributions", ['amount' => egp($amount), ...$data]);
    $this->balance = fn (Account $account): int => Tenants::within($this->workspace, fn () => Account::query()->findOrFail($account->id)->current_balance->amount);
});

it('starts a goal, changes it and puts it away', function () {
    $action = proposed($this, 'save_goal', ['name' => 'Trip', 'target' => '12000', 'target_on' => '2027-06-30', 'account_id' => $this->savings->id]);
    expect($action['card'])->toMatchArray(['title' => 'New goal', 'icon' => 'target', 'summary' => 'Trip', 'amount' => egp(1200000), 'link' => null])
        ->and(rows($action['card']))->toBe(['Name' => 'Trip', 'How much you need' => egp(1200000), 'When you need it' => '2027-06-30', 'Each month' => egp(200000), 'Kept in' => 'Savings', 'Who sees it' => 'Everyone in the workspace'])
        ->and(read($this, 'goals'))->toBe([]);
    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('goal')->and(read($this, "goals/{$link['id']}"))->toMatchArray(['name' => 'Trip', 'target' => egp(1200000)]);

    $change = proposed($this, 'save_goal', ['goal_id' => $link['id'], 'target' => '18000', 'account_id' => '']);
    expect(rows($change['card']))->toBe(['How much you need' => [egp(1200000), egp(1800000)], 'Each month' => [egp(200000), egp(300000)], 'Kept in' => ['Savings', null]]);
    $away = proposed($this, 'save_goal', ['goal_id' => $link['id'], 'is_archived' => true]);
    expect(rows($away['card']))->toBe(['Status' => ['Saving for it', 'Put away']]);
    expect(toldClaude($this, 'save_goal', ['goal_id' => $link['id'], 'name' => 'Trip'])['code'])->toBe('invalid_input')
        ->and(toldClaude($this, 'save_goal', ['goal_id' => $link['id'], 'currency' => 'USD'])['code'])->toBe('invalid_input');
});

it('puts money aside without moving any, and says when a goal is reached', function () {
    Event::fake([GoalReached::class]);
    $goal = ($this->goal)();
    ($this->put)($goal, 900000);
    $action = proposed($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '1000', 'note' => 'Eid']);
    expect($action['card'])->toMatchArray(['title' => 'Put money aside', 'summary' => 'Car', 'amount' => egp(100000), 'note' => 'This is a note: it moves no money between accounts.'])
        ->and(rows($action['card']))->toBe(['Goal' => 'Car', 'Date' => '2027-01-10', 'Note' => 'Eid', 'You have saved' => [egp(900000), egp(1000000)], 'Status' => ['Saving for it', 'Reached'], 'Who sees it' => 'Everyone in the workspace'])
        ->and(read($this, "goals/{$goal['id']}"))->toMatchArray(['status' => 'active', 'saved' => egp(900000)]);
    Event::assertNotDispatched(GoalReached::class);

    expect(confirm($this, $action['id'])->assertOk()->json('data.card.link'))->toBe(['type' => 'goal', 'id' => $goal['id']])
        ->and(read($this, "goals/{$goal['id']}")['status'])->toBe('reached')->and(($this->balance)($this->cash))->toBe(100000);

    $put = toldClaude($this, 'list_goals', ['goal_id' => $goal['id']])['contributions'];
    expect($put[0])->toMatchArray(['amount' => '1000.00 EGP', 'note' => 'Eid', 'by' => $this->owner->name]);
    $out = proposed($this, 'put_aside', ['goal_id' => $goal['id'], 'contribution_id' => $put[0]['id']]);
    expect($out['card'])->toMatchArray(['title' => 'Take this out of the goal?', 'button' => 'Remove', 'is_danger' => true, 'amount' => egp(100000), 'note' => 'It leaves the goal. No transaction and no balance changes.'])
        ->and(rows($out['card']))->toMatchArray(['You have saved' => [egp(1000000), egp(900000)], 'Still to save' => egp(100000), 'Status' => ['Reached', 'Saving for it']]);
    confirm($this, $out['id'])->assertOk();
    expect(read($this, "goals/{$goal['id']}")['saved'])->toBe(egp(900000))
        ->and(toldClaude($this, 'put_aside', ['goal_id' => $goal['id'], 'contribution_id' => $goal['id']])['code'])->toBe('invalid_input');
});

it('moves the money too when both accounts are named, in one tap', function () {
    $goal = ($this->goal)();
    $action = proposed($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '400', 'from_account_id' => $this->cash->id, 'to_account_id' => $this->savings->id]);
    expect($action['card']['note'])->toBe('This also records the transfer between the accounts.')
        ->and(rows($action['card']))->toBe(['Goal' => 'Car', 'From' => 'Cash', 'Into' => 'Savings', 'Date' => '2027-01-10', 'You have saved' => [egp(0), egp(40000)], 'Still to save' => egp(960000), 'Who sees it' => 'Everyone in the workspace'])
        ->and(transactionsOf($this))->toBe(0);
    confirm($this, $action['id'])->assertOk();
    $transfer = read($this, 'transactions?filter[type]=transfer')[0];
    expect([($this->balance)($this->cash), ($this->balance)($this->savings)])->toBe([60000, 40000])
        ->and(read($this, "goals/{$goal['id']}/contributions")[0]['transaction_id'])->toBe($transfer['direction'] === 'out' ? $transfer['id'] : $transfer['counterpart']['transaction_id']);
    Transactions::assertBalanced($this->workspace);

    // The same money does not count twice.
    $again = toldClaude($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '1', 'transaction_id' => $transfer['id']]);
    expect($again['code'])->toBe('validation_failed');
});

it('puts aside from what is recorded, on its day', function () {
    $goal = ($this->goal)();
    $income = Transactions::income($this->workspace, $this->cash, 50000, ['occurred_on' => '2027-01-03', 'description' => 'Salary']);
    $action = proposed($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '100', 'transaction_id' => $income->id]);
    expect(rows($action['card']))->toMatchArray(['From' => 'Salary', 'Its amount' => egp(50000), 'Date' => '2027-01-03']);
    confirm($this, $action['id'])->assertOk();
    expect(transactionsOf($this))->toBe(1);
});

it('puts aside what arrived from an account in another currency', function () {
    $goal = ($this->goal)();
    Rates::feed('2027-01-10', ['EGP' => '50']);
    $dollars = Accounts::make($this->workspace, ['name' => 'Dollars', 'currency' => 'USD'], 50000);
    $refused = toldClaude($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '5000', 'from_account_id' => $dollars->id, 'to_account_id' => $this->savings->id]);
    expect($refused['message'])->toContain('`record_transfer`')->toContain('`find_transactions`')->toContain('"in"');

    $move = proposed($this, 'record_transfer', ['from_account_id' => $dollars->id, 'to_account_id' => $this->savings->id, 'amount' => '100', 'received' => '5000']);
    $left = confirm($this, $move['id'])->assertOk()->json('data.card.link.id');
    // The card names the side that left, which is not in the currency of the goal.
    expect(toldClaude($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '5000', 'transaction_id' => $left])['code'])->toBe('validation_failed');

    $arrived = array_find(toldClaude($this, 'find_transactions', ['type' => 'transfer'])['data'], fn (array $one) => $one['direction'] === 'in');
    expect($arrived['amount'])->toBe('5000.00 EGP');
    $action = proposed($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '5000', 'transaction_id' => $arrived['id']]);
    expect(rows($action['card']))->toMatchArray(['Its amount' => egp(500000), 'You have saved' => [egp(0), egp(500000)]]);
    confirm($this, $action['id'])->assertOk();
    expect(read($this, "goals/{$goal['id']}")['saved'])->toBe(egp(500000));
});

it('shows what a goal loses when its transaction is removed', function () {
    $goal = ($this->goal)(['target' => egp(100000)]);
    $other = ($this->goal)(['name' => 'Trip']);
    ($this->goal)(['name' => 'Visa']);
    $income = Transactions::income($this->workspace, $this->cash, 50000, ['description' => 'Salary']);
    ($this->put)($goal, 70000);
    ($this->put)($goal, 30000, ['transaction_id' => $income->id]);
    ($this->put)($other, 5000, ['transaction_id' => $income->id]);
    $input = ['transaction_id' => $income->id, 'reason' => 'Entered twice'];

    // It cannot be made less than what was put aside, and more changes no goal.
    expect(toldClaude($this, 'change_transaction', ['transaction_id' => $income->id, 'amount' => '100'])['code'])->toBe('transaction_in_use');
    confirm($this, proposed($this, 'change_transaction', ['transaction_id' => $income->id, 'amount' => '600'])['id'])->assertOk();
    expect(read($this, "goals/{$goal['id']}"))->toMatchArray(['saved' => egp(100000), 'status' => 'reached']);

    $action = proposed($this, 'remove_transaction', $input);
    $lines = array_map(fn (array $row): array => [$row['label'], $row['was'], $row['value']], $action['card']['rows']);
    expect(array_slice($lines, 4, 4))->toBe([['Goal', null, 'Car'], ['You have saved', egp(100000), egp(70000)], ['Still to save', null, egp(30000)], ['Status', 'Reached', 'Saving for it']])
        ->and(array_slice($lines, 8))->toBe([['Goal', null, 'Trip'], ['You have saved', egp(5000), egp(0)], ['Still to save', null, egp(1000000)]])
        ->and(read($this, "goals/{$goal['id']}")['status'])->toBe('reached');

    // Somebody who may not see goals learns nothing of them.
    $clerk = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['assistant.view', 'accounts.view', 'transactions.view', 'transactions.delete', 'transactions.manage']));
    DB::table('ai_consents')->insert(['id' => strtolower((string) Str::ulid()), 'user_id' => $clerk->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $this->claude->calls('remove_transaction', $input);
    expect(rows(say($this, 'Remove it', $clerk)['actions'][0]['card']))->toHaveKey('Why')->not->toHaveKey('Goal');

    confirm($this, $action['id'])->assertOk();
    expect(read($this, "goals/{$goal['id']}"))->toMatchArray(['saved' => egp(70000), 'status' => 'active']);
});

it('shows nothing of a private account to others, and never takes one for a goal', function () {
    $goal = ($this->goal)();
    $member = Tenants::member($this->workspace);
    $private = Accounts::make($this->workspace, ['name' => 'Secret', 'visibility' => 'private', 'currency' => 'EGP'], 50000, $member);
    $spent = Transactions::income($this->workspace, $private, 900, as: $member);

    foreach ([['transaction_id' => $spent->id], ['from_account_id' => $private->id, 'to_account_id' => $this->savings->id]] as $input) {
        $answer = toldClaude($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '5', ...$input]);
        expect($answer['code'])->toBeIn(['validation_failed', 'not_found'])->and(json_encode($answer))->not->toContain('Secret');
    }
    expect(toldClaude($this, 'save_goal', ['goal_id' => $goal['id'], 'account_id' => $private->id])['code'])->toBe('validation_failed');

    $mine = Accounts::make($this->workspace, ['name' => 'Mine', 'visibility' => 'private', 'currency' => 'EGP'], 50000);
    expect(toldClaude($this, 'put_aside', ['goal_id' => $goal['id'], 'amount' => '5', 'from_account_id' => $mine->id, 'to_account_id' => $this->savings->id])['message'])->toContain('private')
        ->and(transactionsOf($this))->toBe(1);
});

it('lists goals with what all of them need each month', function () {
    ($this->goal)(['target_on' => '2027-02-01']);
    ($this->goal)(['name' => 'Trip', 'target' => egp(200000), 'target_on' => '2027-02-01']);
    ($this->goal)(['name' => 'Visa', 'target' => ['amount' => 20000, 'currency' => 'USD'], 'target_on' => '2027-01-31']);
    $old = ($this->goal)(['name' => 'Old']);
    api($this)->patchJson("/api/v1/goals/{$old['id']}", ['is_archived' => true])->assertOk();

    $list = toldClaude($this, 'list_goals');
    expect(array_column($list['data'], 'name'))->toEqualCanonicalizing(['Car', 'Trip', 'Visa'])
        ->and($list['needed_each_month'])->toEqualCanonicalizing(['6000.00 EGP', '200.00 USD'])
        ->and(toldClaude($this, 'list_goals', ['include_archived' => true])['data'])->toHaveCount(4);
});

it('deletes a goal with what was put in', function () {
    $goal = ($this->goal)();
    ($this->put)($goal, 500);
    $delete = proposed($this, 'delete_record', ['type' => 'goal', 'id' => $goal['id']]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this goal?', 'is_danger' => true, 'note' => 'It is deleted for good, with every note of what was put in. No transaction and no balance changes.'])
        ->and(rows($delete['card']))->toBe(['Name' => 'Car', 'How much you need' => egp(1000000), 'You have saved' => egp(500)]);
    confirm($this, $delete['id'])->assertOk();
    expect(read($this, 'goals'))->toBe([]);
});

it('offers goals only to who may save, and only while they are on', function () {
    $writes = ['save_goal', 'put_aside'];
    expect(toolsFor($this))->toContain('list_goals', ...$writes)
        ->and(array_values(array_intersect(toolsFor($this, Role::VIEWER), ['list_goals', ...$writes])))->toBe(['list_goals']);
    Features::disable($this->workspace, 'goals');
    expect(array_intersect(toolsFor($this), ['list_goals', ...$writes]))->toBe([]);
});
