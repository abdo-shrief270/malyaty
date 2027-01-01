<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\CreditCards\Jobs\RememberPaid;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2027-01-10 12:00:00');
    chatting($this);
    Features::enable($this->workspace, 'credit_cards');
    $this->visa = plasticCard($this);
    $this->terms = fn (array $data = [], ?Account $card = null) => api($this)->putJson('/api/v1/accounts/'.($card ?? $this->visa)->id.'/card', ['limit' => egp(5000000), 'statement_day' => 5, 'due_day' => 25, ...$data])->assertOk();
});

/** A card that owed 2,000.00 when it was added, without settings. */
function plasticCard(object $test, array $data = []): Account
{
    return Accounts::make($test->workspace, ['type' => 'credit_card', 'name' => 'Visa', 'currency' => 'EGP', 'opening_on' => '2026-11-01', 'last_four' => '4242', ...$data], -200000, as: $test->owner);
}

it('sets up a card, and says what is to pay from then on', function () {
    $action = proposed($this, 'save_credit_card', ['account_id' => $this->visa->id, 'limit' => '50000', 'statement_day' => 5, 'due_day' => 25, 'monthly_interest_rate' => '3.5%', 'annual_fee' => '600', 'annual_fee_month' => 3, 'reward_type' => 'cashback', 'reward_rate' => '1.5']);
    expect($action['card'])->toMatchArray(['title' => 'Settings of the credit card', 'icon' => 'credit-card', 'summary' => 'Visa', 'button' => 'Save', 'note' => null])
        ->and(rows($action['card']))->toBe(['Credit card' => 'Visa', 'Limit' => egp(5000000), 'Day of the statement' => '5', 'Last day of the month to pay' => '25', 'The least to pay' => '5%', 'Interest a month' => '3.5%', 'Yearly fee' => egp(60000), 'Taken in' => 'March',
            'It gives you' => 'Money back', 'How much' => '1.5%', 'To pay now' => egp(200000), 'To pay by' => '2027-01-25', 'You can still use' => egp(4800000), 'Who sees it' => 'Everyone who may see accounts here'])
        ->and(read($this, "accounts/{$this->visa->id}/card")['settings'])->toBeNull()->and(read($this, "accounts/{$this->visa->id}/statements"))->toBe([]);
    confirm($this, $action['id'])->assertOk()->assertContract()->assertJsonPath('data.card.link', ['type' => 'card', 'id' => $this->visa->id]);

    // The rest stays as it is.
    $change = proposed($this, 'save_credit_card', ['account_id' => $this->visa->id, 'due_day' => 20, 'annual_fee' => '0']);
    expect(rows($change['card']))->toBe(['Credit card' => 'Visa', 'Last day of the month to pay' => ['25', '20'], 'Yearly fee' => [egp(60000), null], 'To pay by' => ['2027-01-25', '2027-01-20'], 'Who sees it' => 'Everyone who may see accounts here'])
        ->and($change['card']['note'])->toContain('from the next statement on');
    confirm($this, $change['id'])->assertOk();
    expect(read($this, "accounts/{$this->visa->id}/card")['settings'])->toMatchArray(['limit' => egp(5000000), 'due_day' => 20, 'monthly_interest_rate' => '3.5', 'reward_rate' => '1.5'])
        ->and(toldClaude($this, 'save_credit_card', ['account_id' => $this->visa->id, 'due_day' => 20])['message'])->toContain('Nothing would change')
        ->and(toldClaude($this, 'save_credit_card', ['account_id' => $this->cash->id, 'limit' => '5'])['code'])->toBe('not_found');
});

it('tells Claude how the cards stand', function () {
    expect(toldClaude($this, 'list_credit_cards')['data'][0])->toMatchArray(['used' => '2000.00 EGP', 'has_no_settings' => true]);
    ($this->terms)(['annual_fee' => egp(60000), 'annual_fee_month' => 1]);
    made($this, "accounts/{$this->visa->id}/rewards", ['kind' => 'cashback', 'value' => 1250]);
    made($this, "accounts/{$this->visa->id}/rewards", ['kind' => 'points', 'value' => 1250]);
    $one = toldClaude($this, 'list_credit_cards')['data'][0];
    expect($one)->toMatchArray(['to_pay' => ['amount' => '2000.00 EGP', 'minimum' => '100.00 EGP', 'due_on' => '2027-01-25', 'days_left' => 15], 'available' => '48000.00 EGP', 'suggestions' => [['kind' => 'annual_fee', 'amount' => '600.00 EGP']]])
        ->not->toHaveKeys(['statements', 'rewards', 'has_no_settings'])->and($one['account'])->not->toHaveKey('last_four');
    $all = toldClaude($this, 'list_credit_cards', ['account_id' => $this->visa->id])['data'][0];
    expect(array_column($all['rewards'], 'value', 'kind'))->toBe(['points' => 1250, 'cashback' => '12.50 EGP'])->and($all['statements'][0])->toMatchArray(['balance' => '2000.00 EGP', 'status' => 'open']);
});

it('pays a card with a transfer, and says what is left to pay', function () {
    ($this->terms)();
    $ran = [];
    Queue::after(function (JobProcessed $event) use (&$ran): void {
        $ran[] = $event->job->resolveName();
    });
    $pay = proposed($this, 'record_transfer', ['from_account_id' => $this->cash->id, 'to_account_id' => $this->visa->id, 'amount' => '600']);
    expect(rows($pay['card']))->toBe(['From' => 'Cash', 'Into' => 'Visa', 'Date' => '2027-01-10', 'To pay now' => [egp(200000), egp(140000)], 'You can still use' => [egp(4800000), egp(4860000)]])
        ->and($ran)->not->toContain(RememberPaid::class);
    confirm($this, $pay['id'])->assertOk();
    expect($ran)->toContain(RememberPaid::class)
        ->and(rows(proposed($this, 'record_transfer', ['from_account_id' => $this->cash->id, 'to_account_id' => $this->visa->id, 'amount' => '1400'])['card']))->toMatchArray(['To pay now' => [egp(140000), egp(0)]]);

    // It was paid before the tap.
    $again = proposed($this, 'record_transfer', ['from_account_id' => $this->cash->id, 'to_account_id' => $this->visa->id, 'amount' => '100']);
    made($this, 'transactions/transfer', ['from_account_id' => $this->cash->id, 'to_account_id' => $this->visa->id, 'amount' => egp(5000)]);
    confirm($this, $again['id'])->assertApiError(409, 'assistant_action_changed');

    $this->claude->says('Hello');
    say($this, 'Hi');
    expect(array_last($this->claude->requests)['system'][0]['text'])->toContain('Paying the card is `record_transfer`');
});

it('records what the bank took once', function () {
    ($this->terms)(['annual_fee' => egp(60000), 'annual_fee_month' => 1]);
    $fee = proposed($this, 'record_credit_card_fee', ['account_id' => $this->visa->id, 'kind' => 'annual_fee']);
    expect($fee['card'])->toMatchArray(['title' => 'Expense', 'icon' => 'arrow-up-right', 'amount' => egp(60000)])->and($fee['card']['note'])->toContain('worked this out')
        ->and(rows($fee['card']))->toMatchArray(['From' => 'Visa', 'Date' => '2027-01-10'])->toHaveKey('Category')
        ->and(transactionsOf($this))->toBe(0);
    $real = proposed($this, 'record_credit_card_fee', ['account_id' => $this->visa->id, 'kind' => 'annual_fee', 'amount' => '650', 'date' => '2027-01-08']);
    expect($real['card'])->toMatchArray(['amount' => egp(65000), 'note' => null]);
    confirm($this, $real['id'])->assertOk()->assertJsonPath('data.card.link.type', 'transaction');
    confirm($this, $fee['id'])->assertApiError(409, 'assistant_action_failed');
    expect(transactionsOf($this))->toBe(1)->and(toldClaude($this, 'record_credit_card_fee', ['account_id' => $this->visa->id, 'kind' => 'annual_fee'])['message'])->toContain('This is not suggested');
});

it('keeps notes of what a card gave, and takes them away', function () {
    $back = proposed($this, 'add_credit_card_reward', ['account_id' => $this->visa->id, 'kind' => 'cashback', 'value' => '12.50', 'note' => 'December']);
    expect($back['card'])->toMatchArray(['title' => 'Cashback from the card', 'icon' => 'coins', 'amount' => egp(1250), 'sign' => 0, 'note' => 'This is only a note and moves no money.'])
        ->and(rows($back['card']))->toBe(['Credit card' => 'Visa', 'Date' => '2027-01-10', 'Note' => 'December', 'Who sees it' => 'Everyone who may see accounts here']);
    confirm($this, $back['id'])->assertOk()->assertJsonPath('data.card.link.type', 'card');
    $points = proposed($this, 'add_credit_card_reward', ['account_id' => $this->visa->id, 'kind' => 'points', 'value' => '300']);
    expect($points['card'])->toMatchArray(['title' => 'Points from the card', 'amount' => null])->and(rows($points['card']))->toMatchArray(['Points' => '300'])
        ->and(toldClaude($this, 'add_credit_card_reward', ['account_id' => $this->visa->id, 'kind' => 'points', 'value' => '12.50'])['message'])->toContain('whole number');

    $rewards = read($this, "accounts/{$this->visa->id}/rewards");
    expect($rewards)->toHaveCount(1)->and($rewards[0]['value'])->toBe(1250);
    $gone = proposed($this, 'delete_record', ['type' => 'credit_card_reward', 'account_id' => $this->visa->id, 'id' => $rewards[0]['id']]);
    expect($gone['card'])->toMatchArray(['title' => 'Delete this note?', 'button' => 'Delete', 'is_danger' => true, 'note' => 'It was only a note, so no money moves.', 'amount' => egp(1250)]);
    confirm($this, $gone['id'])->assertOk();
    expect(read($this, "accounts/{$this->visa->id}/rewards"))->toBe([]);
});

it('says what a new credit card switches on', function () {
    DB::table('workspace_modules')->where('workspace_id', $this->workspace->id)->whereIn('module_key', ['credit_cards', 'scheduled', 'planning', 'forecast', 'calendar'])->delete();
    $new = proposed($this, 'create_account', ['type' => 'credit_card', 'name' => 'Mastercard', 'balance' => '-100']);
    expect(array_column(array_filter($new['card']['rows'], fn (array $row): bool => $row['label'] === 'Also switches on'), 'value'))->toContain('credit_cards');
});

it('shows a private card to nobody else, and lets a viewer only look', function () {
    $hidden = plasticCard($this, ['name' => 'Secret card', 'visibility' => 'private']);
    $action = proposed($this, 'save_credit_card', ['account_id' => $hidden->id, 'limit' => '100', 'statement_day' => 1, 'due_day' => 20]);
    expect(rows($action['card'])['Who sees it'])->toBe('Only you');
    confirm($this, $action['id'])->assertOk();

    $member = Tenants::member($this->workspace, Role::ADMIN);
    DB::table('ai_consents')->insert(['id' => strtolower((string) str()->ulid()), 'user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);
    $from = count($this->claude->requests);
    $this->claude->calls('list_credit_cards')->calls('list_credit_cards', ['account_id' => $hidden->id])->calls('save_credit_card', ['account_id' => $hidden->id, 'limit' => '5'])
        ->calls('add_credit_card_reward', ['account_id' => $hidden->id, 'kind' => 'points', 'value' => '5'])->calls('record_credit_card_fee', ['account_id' => $hidden->id, 'kind' => 'interest'])->says('You cannot.');
    expect(say($this, 'My cards?', $member)['actions'])->toBe([])->and(json_encode(array_slice($this->claude->requests, $from)))->not->toContain('Secret card')->toContain('Visa');

    $tools = ['save_credit_card', 'record_credit_card_fee', 'add_credit_card_reward'];
    expect(toolsFor($this))->toContain('list_credit_cards', ...$tools)->and(toolsFor($this, Role::VIEWER))->toContain('list_credit_cards')->not->toContain(...$tools);
    Features::disable($this->workspace, 'credit_cards');
    expect(array_intersect(toolsFor($this), ['list_credit_cards', ...$tools]))->toBe([])
        // Paying one is a transfer all the same.
        ->and(rows(proposed($this, 'record_transfer', ['from_account_id' => $this->cash->id, 'to_account_id' => $this->visa->id, 'amount' => '1'])['card']))->toBe(['From' => 'Cash', 'Into' => 'Visa', 'Date' => '2027-01-10']);
});

it('has every word of these cards in Arabic', function () {
    ($this->terms)(['annual_fee' => egp(60000), 'annual_fee_month' => 1]);
    api($this)->patchJson('/api/v1/me', ['locale' => 'ar']);
    $this->claude->callsAll([
        ['save_credit_card', ['account_id' => $this->visa->id, 'due_day' => 20, 'min_payment_percent' => '6', 'monthly_interest_rate' => '3', 'late_fee' => '50', 'annual_fee_month' => 12, 'cash_advance_fee_percent' => '4', 'reward_type' => 'points', 'reward_rate' => '2']],
        ['record_credit_card_fee', ['account_id' => $this->visa->id, 'kind' => 'annual_fee']],
        ['add_credit_card_reward', ['account_id' => $this->visa->id, 'kind' => 'points', 'value' => '5']],
    ]);
    $actions = api($this)->withHeader('Accept-Language', 'ar')->postJson('/api/v1/assistant/conversations', ['text' => 'سجل'])->assertCreated()->json('data.messages.1.actions');
    expect($actions)->toHaveCount(3);
    foreach ($actions as $action) {
        expect(json_encode(Arr::only($action['card'], ['title', 'button', 'done', 'note', 'rows']), JSON_UNESCAPED_UNICODE))->not->toContain('assistant::');
    }
});
