<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2027-02-09 12:00:00');
    working($this);
    Features::enable($this->workspace, 'zakat', 'scheduled');
    Metals::own($this->workspace, '2027-02-09', 620000);
    $this->thing = fn (array $data = []): array => made($this, 'holdings', ['type' => 'vehicle', 'name' => 'Car', 'worth' => egp(30000000), ...$data]);
    $this->certificate = fn (array $data = []): array => made($this, 'holdings', ['type' => 'certificate', 'name' => 'Platinum', 'purchase_amount' => egp(30000000), 'purchased_on' => '2025-11-20', 'matures_on' => '2028-11-20',
        'return_rate' => '18', 'payout_frequency' => 'monthly', 'payout_account_id' => $this->cash->id, ...$data]);
    // So that a zakat is due: 1,000,000 pounds and what is in cash.
    $this->rich = fn () => Accounts::make($this->workspace, ['name' => 'Bank', 'type' => 'bank', 'currency' => 'EGP'], 99900000);
    $this->agreed = function (string|Role $role = 'admin'): User {
        $member = Tenants::member($this->workspace, $role);
        AiConsent::query()->create(['user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);

        return $member;
    };
});

/** What a member is offered of these tools. */
function worthTools(object $test, ?User $as = null): array
{
    $test->claude->says('Hello');
    say($test, 'Hi', $as);

    return array_values(array_intersect(array_column(array_last($test->claude->requests)['tools'], 'name'), ['show_worth', 'save_holding', 'show_zakat', 'save_zakat', 'pay_zakat']));
}

/** All of a card in Arabic too, so that no word of it is missing. */
function worthWords(object $test, array $action): string
{
    $conversation = DB::table('assistant_messages')->join('assistant_actions', 'assistant_actions.message_id', '=', 'assistant_messages.id')->where('assistant_actions.id', $action['id'])->value('conversation_id');
    $shown = '';
    foreach (['en', 'ar'] as $locale) {
        $shown = (string) json_encode(api($test)->withHeader('Accept-Language', $locale)->getJson("/api/v1/assistant/conversations/{$conversation}")->assertOk()->assertContract()->json('data.messages.1.actions'), JSON_UNESCAPED_UNICODE);
        expect($shown)->not->toContain('cards.');
    }
    api($test)->withHeader('Accept-Language', 'en');

    return $shown;
}

it('adds gold at the price of the day, and says who sees it', function () {
    $action = proposed($this, 'save_holding', ['type' => 'gold', 'name' => 'Ring', 'grams' => '40', 'karat' => 21, 'paid' => '200000', 'bought_on' => '2026-03-01']);
    expect($action['card'])->toMatchArray(['title' => 'Something you own', 'icon' => 'gem', 'amount' => egp(24800000), 'button' => 'Save', 'link' => null, 'note' => 'No account changes. What you paid for it is not recorded as spending with this.'])
        ->and(rows($action['card']))->toBe(['Name' => 'Ring', 'What it is' => 'Gold', 'Weight in grams' => '40', 'Karat' => '21', 'A gram costs' => egp(620000), 'You paid' => egp(20000000), 'Yours since' => '2026-03-01', 'Who sees it' => 'Everyone in the workspace'])
        ->and(read($this, 'holdings'))->toBe([])->and(worthWords($this, $action))->toContain('ذهب');
    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('holding')->and(read($this, "holdings/{$link['id']}"))->toMatchArray(['name' => 'Ring', 'visibility' => 'workspace', 'grams' => '40'])->and(transactionsOf($this))->toBe(0);

    $secret = proposed($this, 'save_holding', ['type' => 'other', 'name' => 'Silver', 'worth' => '5000', 'is_private' => true]);
    expect(rows($secret['card']))->toBe(['Name' => 'Silver', 'What it is' => 'Something else', 'Who sees it' => 'Only you']);
    expect(toldClaude($this, 'save_holding', ['type' => 'gold', 'name' => 'Ring', 'grams' => '40'])['code'])->toBe('validation_failed')
        ->and(toldClaude($this, 'save_holding', ['type' => 'vehicle', 'name' => 'Car', 'worth' => '5', 'worth_on' => '2026-01-01'])['code'])->toBe('invalid_input');
});

it('says that gold without a price is not counted yet', function () {
    DB::table('metal_prices')->delete();
    $action = proposed($this, 'save_holding', ['type' => 'gold', 'name' => 'Ring', 'grams' => '40', 'karat' => 21]);
    expect($action['card'])->toMatchArray(['amount' => null, 'note' => 'The price of gold is not known yet, so it is not counted until it is. No account changes.']);
});

it('plans what a certificate pays with it, on the card', function () {
    $input = ['type' => 'certificate', 'name' => 'Platinum', 'paid' => '300000', 'bought_on' => '2025-11-20', 'matures_on' => '2028-11-20', 'yearly_rate' => '18%', 'pays' => 'monthly', 'pays_into' => $this->cash->id];
    $action = proposed($this, 'save_holding', $input);
    expect($action['card'])->toMatchArray(['icon' => 'landmark', 'amount' => egp(30000000), 'note' => 'What it pays is planned as income, and waits each time until you confirm it. No account changes now, and what you put in is not recorded as spending with this.'])
        ->and(rows($action['card']))->toBe(['Name' => 'Platinum', 'What it is' => 'Savings certificate', 'You put in' => egp(30000000), 'Began' => '2025-11-20', 'Ends' => '2028-11-20', 'A year' => '18%', 'Pays' => 'Every month', 'Pays each time' => egp(450000),
            'Into the account' => 'Cash', 'Pays next' => '2027-02-20', 'What it pays' => 'Planned as income, and waits until you confirm it', 'Category' => 'Certificates and savings returns', 'Who sees it' => 'Everyone in the workspace'])
        ->and(read($this, 'scheduled-items'))->toBe([]);
    worthWords($this, $action);
    confirm($this, $action['id'])->assertOk();
    expect(read($this, 'scheduled-items')[0])->toMatchArray(['title' => 'Platinum', 'amount' => egp(450000), 'posting_mode' => 'confirm']);

    // A private one does not pay into an account that everybody sees.
    expect(toldClaude($this, 'save_holding', [...$input, 'is_private' => true])['code'])->toBe('validation_failed');
    foreach (['planning', 'forecast', 'calendar', 'credit_cards', 'scheduled'] as $module) {
        Features::disable($this->workspace, $module);
    }
    $off = proposed($this, 'save_holding', $input);
    expect(rows($off['card'])['What it pays'])->toBe('Not planned: the feature for what repeats is off')->and($off['card']['note'])->toStartWith('No account changes.');
});

it('changes the plan with the certificate, and shows what was set at the plan itself', function () {
    $holding = ($this->certificate)();
    $item = $holding['payout']['scheduled_item_id'];
    $action = proposed($this, 'save_holding', ['holding_id' => $holding['id'], 'yearly_rate' => '20']);
    expect($action['card']['note'])->toBe('No account and no transaction changes.')->and(rows($action['card']))->toBe(['Name' => 'Platinum', 'A year' => ['18%', '20%'], 'Pays each time' => [egp(450000), egp(500000)]]);

    // Somebody typed what the bank really pays at the plan.
    api($this)->patchJson("/api/v1/scheduled-items/{$item}", ['amount' => egp(449900)])->assertOk();
    confirm($this, $action['id'])->assertStatus(409);
    $again = proposed($this, 'save_holding', ['holding_id' => $holding['id'], 'yearly_rate' => '20']);
    expect(rows($again['card']))->toMatchArray(['Pays each time' => [egp(450000), egp(500000)], 'Planned each time' => [egp(449900), egp(500000)]]);
    confirm($this, $again['id'])->assertOk();
    expect(read($this, "scheduled-items/{$item}")['amount'])->toBe(egp(500000));

    $stop = proposed($this, 'save_holding', ['holding_id' => $holding['id'], 'plan_payouts' => false]);
    expect(rows($stop['card']))->toBe(['Name' => 'Platinum', 'What it pays' => ['Planned as income, and waits until you confirm it', 'Not planned']]);
    expect(toldClaude($this, 'save_holding', ['holding_id' => $holding['id'], 'yearly_rate' => '20.0'])['code'])->toBe('invalid_input')
        ->and(toldClaude($this, 'save_holding', ['holding_id' => $holding['id'], 'type' => 'gold'])['code'])->toBe('invalid_input');
});

it('ends and deletes one with the payouts that wait', function () {
    $holding = ($this->certificate)();
    $this->travelTo('2027-02-20 12:00:00');
    Tenants::within($this->workspace, fn () => app(ProcessDueOccurrences::class)->handle($holding['payout']['scheduled_item_id']));
    expect(transactionsOf($this))->toBe(1);

    $end = proposed($this, 'save_holding', ['holding_id' => $holding['id'], 'ended_on' => '2027-02-15']);
    expect($end['card'])->toMatchArray(['title' => 'Not yours any more', 'icon' => 'landmark', 'is_danger' => false])
        ->and($end['card']['note'])->toContain('nothing that it would still pay is planned any more')
        ->and(rows($end['card']))->toMatchArray(['Not yours since' => '2027-02-15', 'What it pays' => ['Planned as income, and waits until you confirm it', 'Pays nothing any more'], 'Cancels the waiting payout of' => '2027-02-20']);
    worthWords($this, $end);

    $payouts = proposed($this, 'delete_record', ['type' => 'scheduled', 'id' => $holding['payout']['scheduled_item_id']]);
    expect($payouts['card']['note'])->toContain('These are the payouts of something you own, which stays.')->and(rows($payouts['card'])['The payouts of'])->toBe('Platinum');
    worthWords($this, $payouts);

    $delete = proposed($this, 'delete_record', ['type' => 'holding', 'id' => $holding['id']]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this from what you own?', 'button' => 'Delete', 'is_danger' => true, 'amount' => egp(30000000)])
        ->and(rows($delete['card']))->toBe(['Name' => 'Platinum', 'What it is' => 'Savings certificate', 'Pays each time' => egp(450000), 'Cancels the waiting payout of' => '2027-02-20'])
        ->and(read($this, 'holdings'))->toHaveCount(1)->and(read($this, 'scheduled-items'))->toHaveCount(1);
    confirm($this, $delete['id'])->assertOk();
    expect(read($this, 'holdings'))->toBe([])->and(read($this, 'scheduled-items'))->toBe([]);
});

it('notes a new estimate, in the place of one of the same day', function () {
    $car = ($this->thing)();
    $action = proposed($this, 'save_holding', ['holding_id' => $car['id'], 'worth' => '350000']);
    expect(rows($action['card']))->toBe(['Name' => 'Car', 'Your estimate' => [egp(30000000), egp(35000000)], 'On' => '2027-02-09', 'Worth today' => [egp(30000000), egp(35000000)]]);
    // The day is the one it was asked on.
    $this->travelTo('2027-02-10 12:00:00');
    confirm($this, $action['id'])->assertOk();
    $told = toldClaude($this, 'show_worth', ['holding_id' => $car['id']]);
    expect($told['estimates'])->toHaveCount(1)->and($told['estimates'][0])->toMatchArray(['valued_on' => '2027-02-09', 'amount' => '350000.00 EGP']);

    $gold = made($this, 'holdings', ['type' => 'gold', 'name' => 'Ring', 'grams' => '1', 'karat' => 21]);
    expect(toldClaude($this, 'save_holding', ['holding_id' => $gold['id'], 'worth' => '5'])['code'])->toBe('holding_follows_price');
});

it('shows what is owned, the net worth and the price of gold, with nothing left to work out', function () {
    Accounts::make($this->workspace, ['name' => 'Old', 'opening_on' => '2026-12-01', 'currency' => 'EGP'], 5000);
    made($this, 'holdings', ['type' => 'gold', 'name' => 'Ring', 'grams' => '10', 'karat' => 21, 'purchase_amount' => egp(7000000), 'purchased_on' => '2027-02-01']);
    ($this->thing)(['purchase_amount' => egp(25000000)]);

    [$car, $ring] = toldClaude($this, 'show_worth')['data'];
    expect($car)->toMatchArray(['name' => 'Car', 'more_than_was_paid' => '50000.00 EGP'])->not->toHaveKeys(['is_zakatable', 'can'])
        ->and($ring)->toMatchArray(['grams' => '10', 'less_than_was_paid' => '8000.00 EGP'])->and($ring['worth']['amount'])->toBe('62000.00 EGP');

    $worth = toldClaude($this, 'show_worth', ['what' => 'net_worth', 'months' => 2]);
    expect($worth['net'])->toBe('363050.00 EGP')->and($worth['owns'][0]['holding']['name'])->toBe('Car')
        ->and(array_column($worth['by_month'], 'on'))->toBe(['2026-12-09', '2027-01-09', '2027-02-09'])->and($worth)->not->toHaveKey('change_in_a_year')
        ->and(json_encode($worth))->not->toContain('zakat');

    $prices = toldClaude($this, 'show_worth', ['what' => 'prices', 'grams' => '2.5'])['prices'];
    expect($prices[1])->toMatchArray(['metal' => 'gold', 'karat' => 21, 'price_per_gram' => '6200.00 EGP', 'worth' => '15500.00 EGP', 'is_typed_in_this_workspace' => true]);
});

it('never shows what another member keeps to themselves', function () {
    $other = ($this->agreed)();
    $hidden = api($this, $other)->postJson('/api/v1/holdings', ['type' => 'other', 'name' => 'Secret ring', 'worth' => egp(7777700), 'visibility' => 'private'])->assertCreated()->json('data');
    foreach ([['show_worth', []], ['show_worth', ['holding_id' => $hidden['id']]], ['show_worth', ['what' => 'net_worth', 'months' => 3]], ['save_holding', ['holding_id' => $hidden['id'], 'worth' => '5']], ['delete_record', ['type' => 'holding', 'id' => $hidden['id']]], ['show_zakat', []], ['show_zakat', ['what' => 'settings']]] as [$tool, $input]) {
        expect(json_encode(toldClaude($this, $tool, $input)))->not->toContain('Secret')->not->toContain('77777');
    }
});

it('changes how zakat is worked out, and keeps the one of the year', function () {
    ($this->rich)();
    $car = ($this->thing)();
    $now = toldClaude($this, 'show_zakat');
    expect($now)->toMatchArray(['is_estimate' => true, 'due' => '25000.00 EGP'])->and($now)->not->toHaveKey('due_on');

    $action = proposed($this, 'save_zakat', ['year_began_on' => '2026-02-18', 'nisab_basis' => 'gold', 'counts' => [['type' => 'holding', 'id' => $car['id'], 'counts' => true]]]);
    expect($action['card'])->toMatchArray(['title' => 'How your zakat is worked out', 'icon' => 'heart-handshake', 'note' => 'This is an estimate and not a ruling: scholars differ on what counts, so ask one you trust.'])
        ->and(rows($action['card']))->toBe(['Your year began' => '2026-02-18', 'Counts from now on' => 'Car', 'Zakat as of today' => [egp(2500000), egp(3250000)], 'Due on' => '2027-02-08', 'Who sees it' => 'Only you'])
        ->and(read($this, 'zakat/profile')['is_saved'])->toBeFalse();
    worthWords($this, $action);
    confirm($this, $action['id'])->assertOk()->assertContract()->assertJsonPath('data.card.link', null);

    // A choice made before stays when another one is made, and goes when it is taken back.
    $cash = proposed($this, 'save_zakat', ['counts' => [['type' => 'account', 'id' => $this->cash->id, 'counts' => false]]]);
    expect(rows($cash['card']))->toBe(['Does not count any more' => 'Cash', 'Zakat as of today' => [egp(3250000), egp(3247500)], 'Who sees it' => 'Only you']);
    confirm($this, $cash['id'])->assertOk();
    $back = proposed($this, 'save_zakat', ['counts' => [['type' => 'holding', 'id' => $car['id'], 'counts' => false]]]);
    confirm($this, $back['id'])->assertOk();
    expect(array_column(read($this, 'zakat/profile')['choices'], 'counts', 'name'))->toMatchArray(['Cash' => false, 'Bank' => true, 'Car' => false]);

    $keep = proposed($this, 'save_zakat', ['keep' => true]);
    expect($keep['card'])->toMatchArray(['title' => 'Your zakat of this year', 'amount' => egp(2497500)])
        ->and(rows($keep['card']))->toBe(['Due on' => '2027-02-08', 'What counts' => egp(99900000), 'Least amount (nisab)' => egp(52700000), 'Zakat, as an estimate' => egp(2497500), 'Who sees it' => 'Only you'])
        ->and(read($this, 'zakat/calculations'))->toBe([]);
    $link = confirm($this, $keep['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link)->toBe(['type' => 'zakat', 'id' => read($this, 'zakat/calculations')[0]['id']]);

    // Again, it takes the place of that one.
    Transactions::income($this->workspace, $this->cash, 100);
    confirm($this, proposed($this, 'save_zakat', ['counts' => [['type' => 'account', 'id' => $this->cash->id, 'counts' => true]]])['id'])->assertOk();
    $again = proposed($this, 'save_zakat', ['keep' => true]);
    expect(rows($again['card'])['Zakat, as an estimate'])->toBe([egp(2497500), egp(2500003)]);

    expect(toldClaude($this, 'save_zakat', [])['code'])->toBe('invalid_input')
        ->and(toldClaude($this, 'save_zakat', ['nisab_basis' => 'gold'])['code'])->toBe('invalid_input')
        ->and(toldClaude($this, 'save_zakat', ['counts' => [['type' => 'account', 'id' => $car['id'], 'counts' => true]]])['code'])->toBe('invalid_input');
});

it('records that zakat was paid, says who sees that, and what is left when it is taken back', function () {
    ($this->rich)();
    $private = Accounts::make($this->workspace, ['name' => 'Mine', 'visibility' => 'private', 'currency' => 'EGP'], 0);
    expect(toldClaude($this, 'pay_zakat', ['account_id' => $this->cash->id])['message'])->toContain('`save_zakat`');
    api($this)->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => '2026-02-18'])->assertOk();
    $year = made($this, 'zakat/calculate', []);

    $action = proposed($this, 'pay_zakat', ['account_id' => $this->cash->id, 'amount' => '500']);
    expect($action['card'])->toMatchArray(['title' => 'You paid zakat', 'icon' => 'heart-handshake', 'amount' => egp(50000), 'sign' => 0, 'note' => 'It is recorded as spending. That your zakat is worked out here, and how much it is, only you see.'])
        ->and(rows($action['card']))->toBe(['From' => 'Cash', 'Category' => 'Zakat', 'Date' => '2027-02-09', 'Left of your zakat' => [egp(2500000), egp(2450000)], 'Who sees it' => 'Everyone here who sees this account sees the expense and its category'])
        ->and(transactionsOf($this))->toBe(0);
    worthWords($this, $action);
    expect(confirm($this, $action['id'])->assertOk()->json('data.card.link'))->toBe(['type' => 'zakat', 'id' => $year['id']]);
    $paid = read($this, 'zakat/calculations')[0];
    expect($paid['left'])->toBe(egp(2450000));
    $hidden = proposed($this, 'pay_zakat', ['account_id' => $private->id]);
    expect(rows($hidden['card']))->toMatchArray(['From' => 'Mine', 'Left of your zakat' => [egp(2450000), egp(0)], 'Who sees it' => 'Only you']);
    Transactions::assertBalanced($this->workspace);

    $expense = $paid['payments'][0]['transaction_id'];
    $change = proposed($this, 'change_transaction', ['transaction_id' => $expense, 'amount' => '700']);
    expect(rows($change['card']))->toBe(['Amount' => [egp(50000), egp(70000)], 'Left of your zakat' => [egp(2450000), egp(2430000)]]);
    $input = ['transaction_id' => $expense, 'reason' => 'Entered twice'];
    expect(rows(proposed($this, 'remove_transaction', $input)['card']))->toMatchArray(['Left of your zakat' => [egp(2450000), egp(2500000)]]);

    // Somebody else who removes the same expense learns nothing of a zakat.
    $other = ($this->agreed)();
    $this->claude->calls('remove_transaction', $input);
    $theirs = say($this, 'Remove it', $other)['actions'][0];
    expect(rows($theirs['card']))->toHaveKey('Why')->not->toHaveKey('Left of your zakat');
    $this->claude->calls('pay_zakat', ['account_id' => $this->cash->id, 'year_id' => $year['id']])->calls('show_zakat', ['what' => 'years'])->calls('show_zakat')->says('There is none.');
    say($this, 'And my zakat?', $other);
    $requests = count($this->claude->requests);
    expect($this->claude->toolResult($requests - 3)['code'])->toBe('invalid_input')->and($this->claude->toolResult($requests - 2))->toBe([])->and($this->claude->toolResult($requests - 1))->not->toHaveKey('calculation');
});

it('keeps zakat out of what Claude is told when nobody asked', function () {
    ($this->rich)();
    api($this)->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => '2026-02-18'])->assertOk();
    $year = made($this, 'zakat/calculate', []);
    made($this, "zakat/calculations/{$year['id']}/pay", ['account_id' => $this->cash->id, 'amount' => egp(12300)]);
    $charity = array_find(read($this, 'categories?limit=100&filter[kind]=expense'), fn (array $one): bool => $one['name'] === 'Charity');
    Transactions::expense($this->workspace, $this->cash, 4500, ['lines' => [['category_id' => $charity['id']]]]);
    ($this->thing)();

    $this->claude->gives(['headline' => 'Calm.', 'points' => [['tone' => 'plain', 'title' => 'Giving', 'text' => 'You gave.', 'amount' => null]]]);
    api($this)->postJson('/api/v1/assistant/insights', ['month' => '2027-02'])->assertOk()->assertJsonPath('data.status', 'done');
    $facts = array_last($this->claude->requests)['messages'][0]['content'];
    // The category for all giving has "Zakat" in its name from the start. What was paid as zakat is in its sum and nowhere by itself.
    expect($facts)->toContain('"name":"Charity"')->not->toContain('"Zakat"')->not->toContain('123.00')->not->toContain('25000')->not->toContain('nisab');

    foreach ([['show_worth', []], ['show_worth', ['what' => 'net_worth']]] as [$tool, $input]) {
        expect(json_encode(toldClaude($this, $tool, $input)))->not->toMatch('/zakat/i');
    }
    // The name of a category is all there is of it in what goes with every message.
    $context = array_last($this->claude->requests)['messages'][0]['content'][0]['text'];
    expect(preg_match_all('/"Zakat"/', $context))->toBe(1)->and($context)->not->toContain('25000')->not->toContain('nisab')->not->toContain($year['id']);

    // And nobody reads in the log what was prepared or done here.
    confirm($this, proposed($this, 'save_zakat', ['nisab_basis' => 'silver'])['id'])->assertOk();
    Tenants::within($this->workspace, fn () => expect(ActivityLog::query()->where('action', 'like', '%zakat%')->orWhere('action', 'assistant.action_done')->pluck('private_to')->unique()->all())->toBe([$this->owner->id]));
});

it('shows the net worth of a month beside the one before', function () {
    $facts = function (string $month, ?User $as = null): array {
        $this->claude->gives(['headline' => 'Calm.', 'points' => [['tone' => 'plain', 'title' => 'Worth', 'text' => 'It grew.', 'amount' => null]]]);
        api($this, $as)->postJson('/api/v1/assistant/insights', ['month' => $month])->assertOk()->assertJsonPath('data.status', 'done');
        preg_match('~<month_data>\n(.*)\n</month_data>~s', array_last($this->claude->requests)['messages'][0]['content'], $found);

        return json_decode($found[1], true);
    };
    $old = Accounts::make($this->workspace, ['name' => 'Old', 'opening_on' => '2026-12-15', 'currency' => 'EGP'], 50000);
    Transactions::income($this->workspace, $old, 30000, ['occurred_on' => '2027-01-31']);
    Transactions::expense($this->workspace, $old, 10000, ['occurred_on' => '2027-02-05']);
    $cash = (int) ($this->cash->opening_on <= '2027-01-31') * 100000;

    expect($facts('2027-01')['net_worth'])->toMatchArray(['at_the_end_or_now' => sprintf('%d.00 EGP', (80000 + $cash) / 100), 'difference' => sprintf('%d.00 EGP', (30000 + $cash) / 100)])
        ->and($facts('2027-02')['net_worth']['at_the_end_or_now'])->toBe('1700.00 EGP');

    $clerk = ($this->agreed)(Tenants::role($this->workspace, 'Clerk', ['assistant.view', 'transactions.view', 'holdings.view']));
    expect($facts('2027-02', $clerk))->not->toHaveKey('net_worth');
    Features::disable($this->workspace, 'zakat', 'holdings');
    expect($facts('2027-02'))->not->toHaveKey('net_worth');
});

it('offers these only to who may, and only while they are on', function () {
    expect(worthTools($this))->toBe(['show_worth', 'save_holding', 'show_zakat', 'save_zakat', 'pay_zakat'])
        ->and(worthTools($this, ($this->agreed)(Role::VIEWER)))->toBe(['show_worth', 'show_zakat']);
    Features::disable($this->workspace, 'zakat');
    expect(worthTools($this))->toBe(['show_worth', 'save_holding']);
    Features::disable($this->workspace, 'holdings');
    expect(worthTools($this))->toBe([])->and(toldClaude($this, 'save_holding', ['type' => 'vehicle', 'name' => 'Car', 'worth' => '5'])['code'])->toBe('module_disabled');
});
