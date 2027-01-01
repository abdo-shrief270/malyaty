<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Auth\Models\User;
use App\Modules\Categories\Models\Category;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Scheduled\Jobs\ProcessScheduled;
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
    Features::enable($this->workspace, 'scheduled');
    $this->cashNow = fn (): int => Tenants::within($this->workspace, fn () => Account::query()->findOrFail($this->cash->id)->current_balance->amount);
    // [income, spending] of everything, as the reports count it.
    $this->counted = fn (): array => array_map(fn (string $type): int => api($this)->getJson("/api/v1/reports/by-category?type={$type}&from=2027-01-01&to=2027-12-31")->assertOk()->json('data.total.amount'), ['income', 'expense']);
    $this->shopping = Tenants::within($this->workspace, fn () => Category::query()->where('kind', 'expense')->whereNull('system_key')->whereNull('parent_id')->firstOrFail());
});

/** A loan of 1,000.00 at 12% a year over three months: 340.02, 340.02 and 340.03, of which 10.00, 6.70 and 3.37 are interest. */
function bankLoan(object $test, array $data = []): array
{
    return made($test, 'scheduled-items', ['kind' => 'loan', 'title' => 'Car loan', 'account_id' => $test->cash->id, 'loan' => ['principal' => egp(100000), 'annual_rate' => '12', 'method' => 'reducing'],
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-15', 'total_occurrences' => 3], ...$data]);
}

/** 10.00 a month with four people, and the second turn is ours. */
function savingCircle(object $test): array
{
    return made($test, 'scheduled-items', ['kind' => 'gameya', 'title' => 'Family', 'account_id' => $test->cash->id, 'amount' => egp(1000), 'turn' => 2,
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-15', 'total_occurrences' => 4]]);
}

/** Its open days, as the API has them. */
function openDays(object $test, array $item): array
{
    return read($test, "scheduled-occurrences?filter[scheduled_item_id]={$item['id']}&filter[status]=open&limit=100");
}

function visaOf(object $test, array $account = []): Account
{
    Features::enable($test->workspace, 'credit_cards');
    $card = Accounts::make($test->workspace, ['type' => 'credit_card', 'name' => 'Visa', 'currency' => 'EGP', 'opening_on' => '2026-12-01', ...$account], 0, as: $test->owner);
    api($test)->putJson("/api/v1/accounts/{$card->id}/card", ['limit' => egp(5000000), 'statement_day' => 5, 'due_day' => 25])->assertOk();

    return $card;
}

function talkative(object $test, string $role): User
{
    $member = Tenants::member($test->workspace, $role);
    DB::table('ai_consents')->insert(['id' => strtolower((string) str()->ulid()), 'user_id' => $member->id, 'version' => AiConsents::version(), 'agreed_at' => now()]);

    return $member;
}

it('prepares a bank loan with what it costs, saves nothing, and saves it on the tap', function () {
    // What it starts runs at once in tests, so one that came too early would be seen.
    $ran = [];
    Queue::after(function (JobProcessed $event) use (&$ran): void {
        $ran[] = $event->job->resolveName();
    });
    $action = proposed($this, 'save_plan', ['kind' => 'loan', 'title' => 'Car loan', 'account_id' => $this->cash->id, 'total' => '1000', 'payments' => 3, 'next_on' => '2027-01-15', 'annual_rate' => '12%']);
    expect($action['card'])->toMatchArray(['title' => 'Loan you pay back', 'icon' => 'landmark', 'summary' => 'Car loan', 'amount' => egp(100000), 'sign' => 0, 'button' => 'Save', 'link' => null])
        ->and($action['card']['note'])->toContain('only the interest counts as spending')->toContain('is not recorded here')
        ->and(rows($action['card']))->toBe(['For' => 'Car loan', 'Each payment' => egp(34002), 'Payments in all' => '3', 'How often' => 'Every month', 'First payment' => '2027-01-15', 'Last payment' => '2027-03-15',
            'Interest a year' => '12%', 'Interest on' => 'What is left', 'Still to pay, in all' => egp(102007), 'Of it, interest' => egp(2007), 'From' => 'Cash', 'On the day' => 'Asks you first', 'Who sees it' => 'Everyone who may see accounts here'])
        ->and(read($this, 'scheduled-items'))->toBe([])->and($ran)->not->toContain(ProcessScheduled::class);

    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('scheduled')->and(read($this, "scheduled-items/{$link['id']}"))->toMatchArray(['kind' => 'loan', 'direction' => 'outflow'])
        ->and(($this->cashNow)())->toBe(100000)->and($ran)->toContain(ProcessScheduled::class);
});

it('divides a price itself, and counts what was paid before', function () {
    $fridge = proposed($this, 'save_plan', ['kind' => 'installment', 'title' => 'Fridge', 'account_id' => $this->cash->id, 'total' => '12000', 'payments' => 12, 'paid_before' => 3, 'next_on' => '2027-02-01', 'category_id' => $this->shopping->id]);
    expect($fridge['card'])->toMatchArray(['title' => 'Paid in instalments', 'icon' => 'hand-coins', 'amount' => egp(1200000), 'note' => 'Each payment counts as spending when it is paid.'])
        ->and(rows($fridge['card']))->toMatchArray(['Each payment' => egp(100000), 'Payments in all' => '12', 'Paid already' => '3', 'Next payment' => '2027-02-01', 'Last payment' => '2027-10-01', 'Category' => $this->shopping->name]);
    $id = confirm($this, $fridge['id'])->assertOk()->json('data.card.link.id');
    expect(read($this, "scheduled-items/{$id}")['plan'])->toMatchArray(['count' => 12, 'paid' => 3, 'left' => egp(900000)]);

    // What cannot be divided is paid at the end, and not lost.
    $sofa = proposed($this, 'save_plan', ['kind' => 'installment', 'title' => 'Sofa', 'account_id' => $this->cash->id, 'total' => '10000', 'payments' => 3, 'next_on' => '2027-02-01']);
    expect($sofa['card']['amount'])->toBe(egp(1000000))->and(rows($sofa['card'])['Each payment'])->toBe(egp(333333));
    $sofa = confirm($this, $sofa['id'])->assertOk()->json('data.card.link.id');
    expect(read($this, "scheduled-items/{$sofa}")['plan']['left'])->toBe(egp(1000000));
    $change = proposed($this, 'save_plan', ['plan_id' => $sofa, 'total' => '11000']);
    expect($change['card']['amount'])->toBe(egp(1100000))->and(rows($change['card'])['Each payment'])->toBe([egp(333333), egp(366666)]);

    $circle = proposed($this, 'save_plan', ['kind' => 'gameya', 'title' => 'Family', 'account_id' => $this->cash->id, 'amount' => '500', 'payments' => 10, 'turn' => 4, 'next_on' => '2027-02-01']);
    expect($circle['card'])->toMatchArray(['title' => "Gam'eya", 'icon' => 'users-round', 'amount' => egp(500000)])->and($circle['card']['note'])->toContain('This is saving')
        ->and(rows($circle['card']))->toMatchArray(['Your turn' => '4 / 10', 'You get it on' => '2027-05-01', 'Each payment' => egp(50000)])->not->toHaveKeys(['Category', 'Still to pay, in all']);
});

it('asks for what is missing and refuses what does not belong together', function (array $input, string $says) {
    $input = ['kind' => 'loan', 'title' => 'Loan', 'account_id' => $this->cash->id, 'total' => '1000', 'payments' => 3, 'next_on' => '2027-02-01', ...$input];
    expect(toldClaude($this, 'save_plan', array_filter($input, fn (mixed $value): bool => $value !== null))['message'])->toContain($says);
})->with([
    'no interest' => [[], 'Ask the user how much interest'],
    'a payment of a loan' => [['annual_rate' => '12', 'amount' => '100'], 'works out each payment'],
    'no number of payments' => [['annual_rate' => '12', 'payments' => null], '`payments` is missing'],
    'all of them paid' => [['annual_rate' => '12', 'paid_before' => 3], 'at least one is still to come'],
    'no day' => [['annual_rate' => '12', 'next_on' => null], '`next_on` is missing'],
    'interest in a shop' => [['kind' => 'installment', 'annual_rate' => '12'], 'Only a `loan` has interest'],
    'two amounts' => [['kind' => 'installment', 'amount' => '100'], 'only one of'],
]);

it('turns a purchase on a card into instalments, and says what goes', function () {
    Features::enable($this->workspace, 'goals');
    $visa = visaOf($this);
    $purchase = made($this, 'transactions', ['type' => 'expense', 'account_id' => $visa->id, 'amount' => egp(1000000), 'description' => 'Laptop', 'occurred_on' => '2027-01-08', 'lines' => [['category_id' => $this->shopping->id]]]);
    $action = proposed($this, 'save_plan', ['kind' => 'card_installment', 'title' => 'Laptop', 'account_id' => $visa->id, 'purchase_id' => $purchase['id'], 'payments' => 3, 'next_on' => '2027-02-05', 'bank_fee' => '150']);
    expect($action['card'])->toMatchArray(['title' => 'Instalments on a card', 'icon' => 'credit-card', 'amount' => egp(1000000)])->and($action['card']['note'])->toContain('The purchase is cancelled')
        ->and(rows($action['card']))->toMatchArray(['Each payment' => egp(333333), "The bank's fee" => egp(15000), 'From' => 'Visa', 'Category' => $this->shopping->name, 'Purchase that is cancelled' => 'Laptop', 'Its amount' => egp(1000000), 'Bought on' => '2027-01-08'])
        // The bank keeps as much as it gives back.
        ->not->toHaveKey('You can still use')
        ->and(read($this, "transactions/{$purchase['id']}")['status'])->toBe('posted');
    $id = confirm($this, $action['id'])->assertOk()->json('data.card.link.id');
    expect(read($this, "transactions/{$purchase['id']}")['status'])->toBe('void')->and(read($this, "scheduled-items/{$id}")['plan']['left'])->toBe(egp(1000000));

    // Something new takes its whole price from the limit.
    $new = proposed($this, 'save_plan', ['kind' => 'card_installment', 'title' => 'Phone', 'account_id' => $visa->id, 'total' => '6000', 'payments' => 6, 'next_on' => '2027-02-05']);
    expect(rows($new['card']))->toMatchArray(['You can still use' => [egp(4000000), egp(3400000)]]);

    $stop = proposed($this, 'delete_record', ['type' => 'scheduled', 'id' => $id]);
    expect($stop['card'])->toMatchArray(['is_danger' => true])->and($stop['card']['note'])->toContain('it stays cancelled')
        ->and(rows($stop['card']))->toBe(['For' => 'Laptop', 'Payments made' => '0 / 3', 'Still owed' => egp(1000000), 'You can still use' => [egp(4000000), egp(5000000)]]);
});

it('says that a day is open again when what was recorded for it is taken back', function () {
    $circle = made($this, 'scheduled-items', ['kind' => 'gameya', 'title' => 'Family', 'account_id' => $this->cash->id, 'amount' => egp(50000), 'turn' => 4,
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-15', 'total_occurrences' => 5]]);
    confirm($this, proposed($this, 'settle_scheduled', ['day_id' => openDays($this, $circle)[0]['id']])['id'])->assertOk();
    $paid = array_find(read($this, 'transactions'), fn (array $one): bool => $one['source'] === 'scheduled');

    expect(proposed($this, 'remove_transaction', ['transaction_id' => $paid['id'], 'reason' => 'Mistake'])['card']['note'])->toBe('It stays in your list, marked as cancelled. While it is still planned, its day is open again.');
});

it('says what of a payment is spending and what is not', function () {
    $loan = bankLoan($this);
    $paid = proposed($this, 'settle_scheduled', ['day_id' => openDays($this, $loan)[0]['id']]);
    expect($paid['card'])->toMatchArray(['title' => 'Paid', 'amount' => egp(34002), 'sign' => 0, 'note' => 'Only the interest counts as spending. The rest pays back what you borrowed.'])
        ->and(rows($paid['card']))->toBe(['For' => 'Car loan', 'From' => 'Cash', 'Date' => '2027-01-10', 'Off what you owe' => egp(33002), 'Of it, interest' => egp(1000), 'Category' => 'Money I paid back + Loan interest', 'Payments made' => '1 / 3', 'Still owed' => egp(66998)]);
    confirm($this, $paid['id'])->assertOk();
    expect(($this->counted)())->toBe([0, 1000]);

    // It was taken back: what it paid is owed again.
    $transaction = read($this, 'transactions?filter[type]=expense')[0];
    expect(proposed($this, 'remove_transaction', ['transaction_id' => $transaction['id'], 'reason' => 'Mistake'])['card']['note'])->toContain('What it paid is owed again');

    $skip = proposed($this, 'settle_scheduled', ['day_id' => openDays($this, $loan)[0]['id'], 'skip' => true]);
    expect($skip['card']['note'])->toBe('Nothing is recorded, and this payment does not count as owed any more.')
        ->and(rows($skip['card']))->toMatchArray(['Payments made' => '1 / 3', 'Still owed' => egp(33666)]);

    $fridge = made($this, 'scheduled-items', ['kind' => 'installment', 'title' => 'Fridge', 'account_id' => $this->cash->id, 'amount' => egp(1000), 'category_id' => $this->shopping->id,
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-01-15', 'total_occurrences' => 2]]);
    $part = proposed($this, 'settle_scheduled', ['day_id' => openDays($this, $fridge)[0]['id']]);
    expect($part['card']['note'])->toBe('This counts as spending.')->and(rows($part['card']))->toMatchArray(['Category' => $this->shopping->name, 'Still owed' => egp(1000)]);
});

it('knows that the turn of a gam\'eya comes in, and that none of it is spending or income', function () {
    $days = openDays($this, savingCircle($this));
    $turn = array_find($days, fn (array $day): bool => $day['direction'] === 'inflow');
    $first = proposed($this, 'settle_scheduled', ['day_id' => $days[0]['id']]);
    expect($first['card'])->toMatchArray(['title' => 'Paid', 'sign' => 0, 'note' => 'This is saving, so it does not count as spending.'])
        ->and(rows($first['card']))->toMatchArray(['Payments made' => '1 / 4', 'Still to put in' => egp(3000)]);
    confirm($this, $first['id'])->assertOk();

    $mine = proposed($this, 'settle_scheduled', ['day_id' => $turn['id']]);
    expect($mine['card'])->toMatchArray(['title' => 'Arrived', 'icon' => 'arrow-down-left', 'sign' => 1, 'amount' => egp(4000), 'note' => 'It is your turn. This is saved money, so it does not count as income.'])
        ->and(rows($mine['card']))->toMatchArray(['Into' => 'Cash', 'Category' => "Received from a gam'eya"]);
    confirm($this, $mine['id'])->assertOk();
    expect(($this->counted)())->toBe([0, 0])->and(($this->cashNow)())->toBe(103000);

    $told = toldClaude($this, 'list_scheduled', ['days' => true, 'to' => '2027-12-31', 'include_closed' => true]);
    expect(array_column($told['data'], 'direction'))->toContain('inflow')->and($told['data'][0]['item'])->not->toHaveKey('direction');
});

it('pays all that is left at once', function () {
    $loan = bankLoan($this);
    made($this, 'scheduled-occurrences/'.openDays($this, $loan)[0]['id'].'/confirm', []);
    $all = proposed($this, 'settle_scheduled', ['plan_id' => $loan['id'], 'amount' => '680']);
    expect($all['card'])->toMatchArray(['title' => 'Pay all that is left', 'amount' => egp(68000), 'note' => 'Only the interest counts as spending. The rest pays back what you borrowed.'])
        ->and(rows($all['card']))->toBe(['For' => 'Car loan', 'From' => 'Cash', 'Date' => '2027-01-10', 'Off what you owe' => egp(66998), 'Of it, interest' => egp(1002), 'Category' => 'Money I paid back + Loan interest',
            'Payments made' => ['1 / 3', '3 / 3'], 'Still owed' => [egp(66998), egp(0)]])
        ->and(openDays($this, $loan))->toHaveCount(2);
    // Without an amount it is what is left: no interest of it is due yet.
    expect(proposed($this, 'settle_scheduled', ['plan_id' => $loan['id']])['card'])->toMatchArray(['amount' => egp(66998), 'note' => 'You only give back what you borrowed, so it does not count as spending.']);
    confirm($this, $all['id'])->assertOk()->assertJsonPath('data.card.link.type', 'transaction');
    expect(openDays($this, $loan))->toBe([])->and(toldClaude($this, 'settle_scheduled', ['plan_id' => $loan['id']])['code'])->toBe('nothing_to_settle')
        ->and(toldClaude($this, 'settle_scheduled', ['plan_id' => $loan['id'], 'skip' => true])['code'])->toBe('invalid_input');
});

it('changes the terms as long as nothing was paid, and leaves the rest to save_scheduled', function () {
    $loan = bankLoan($this);
    $longer = proposed($this, 'save_plan', ['plan_id' => $loan['id'], 'payments' => 6]);
    expect($longer['card'])->toMatchArray(['title' => 'Change the payments', 'icon' => 'pencil'])
        ->and(array_keys(rows($longer['card'])))->toBe(['Each payment', 'Payments in all', 'Last payment', 'Still to pay, in all', 'Of it, interest'])
        ->and(rows($longer['card'])['Payments in all'])->toBe(['3', '6']);
    confirm($this, $longer['id'])->assertOk();
    expect(openDays($this, $loan))->toHaveCount(6);
    $rate = proposed($this, 'save_plan', ['plan_id' => $loan['id'], 'annual_rate' => '0']);
    expect(rows($rate['card']))->toMatchArray(['Interest a year' => ['12%', '0%']])
        ->and(toldClaude($this, 'save_plan', ['plan_id' => $loan['id'], 'payments' => 6])['message'])->toContain('Nothing would change');

    expect(toldClaude($this, 'save_scheduled', ['scheduled_id' => $loan['id'], 'amount' => '400'])['message'])->toContain('`save_plan`')
        ->and(toldClaude($this, 'save_scheduled', ['scheduled_id' => $loan['id'], 'starts_on' => '2027-02-01'])['message'])->toContain('`save_plan`')
        ->and(rows(proposed($this, 'save_scheduled', ['scheduled_id' => $loan['id'], 'title' => 'The car'])['card']))->toBe(['For' => ['Car loan', 'The car']])
        ->and(proposed($this, 'save_scheduled', ['scheduled_id' => $loan['id'], 'is_paused' => true])['card']['note'])->toContain('still owed');

    $rent = made($this, 'scheduled-items', ['kind' => 'recurring_expense', 'title' => 'Rent', 'amount' => egp(5000), 'account_id' => $this->cash->id, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-02-01']]);
    expect(toldClaude($this, 'save_plan', ['plan_id' => $rent['id'], 'payments' => 6])['message'])->toContain('`save_scheduled`');

    made($this, 'scheduled-occurrences/'.openDays($this, $loan)[0]['id'].'/confirm', []);
    expect(toldClaude($this, 'save_plan', ['plan_id' => $loan['id'], 'payments' => 9])['code'])->toBe('terms_are_fixed');
});

it('asks again when a payment was made before the tap', function () {
    $loan = bankLoan($this);
    $all = proposed($this, 'settle_scheduled', ['plan_id' => $loan['id']]);
    $change = proposed($this, 'save_plan', ['plan_id' => $loan['id'], 'payments' => 6]);
    made($this, 'scheduled-occurrences/'.openDays($this, $loan)[0]['id'].'/confirm', []);
    confirm($this, $all['id'])->assertApiError(409, 'assistant_action_changed');
    confirm($this, $change['id'])->assertApiError(409, 'assistant_action_failed');
    expect(openDays($this, $loan))->toHaveCount(2);
});

it('tells Claude how far each plan is', function () {
    bankLoan($this);
    savingCircle($this);
    $told = toldClaude($this, 'list_scheduled', ['kind' => 'loan'])['data'];
    expect($told)->toHaveCount(1)->and($told[0]['plan'])->toMatchArray(['count' => 3, 'left' => '1000.00 EGP', 'to_settle' => '1000.00 EGP', 'loan' => ['principal' => '1000.00 EGP', 'annual_rate' => '12', 'method' => 'reducing']])
        ->and($told[0]['next_on'])->toBe('2027-01-15')
        ->and(toldClaude($this, 'list_scheduled', ['kind' => 'gameya'])['data'][0]['plan']['gameya'])->toBe(['turn' => 2, 'turn_on' => '2027-02-15', 'payout' => '40.00 EGP']);
});

it('says who sees it, and shows nobody what is private', function () {
    $box = Accounts::make($this->workspace, ['name' => 'Hidden box', 'visibility' => 'private'], 900000, as: $this->owner);
    $secret = proposed($this, 'save_plan', ['kind' => 'gameya', 'title' => 'Quiet one', 'account_id' => $box->id, 'amount' => '5', 'payments' => 3, 'turn' => 1, 'next_on' => '2027-02-01']);
    expect(rows($secret['card'])['Who sees it'])->toBe('Only you');
    $id = confirm($this, $secret['id'])->assertOk()->json('data.card.link.id');
    $day = openDays($this, ['id' => $id])[0]['id'];
    expect(rows(proposed($this, 'settle_scheduled', ['day_id' => $day])['card'])['Who sees it'])->toBe('Only you')
        ->and(rows(proposed($this, 'settle_scheduled', ['day_id' => $day, 'account_id' => $this->cash->id])['card'])['Who sees it'])->toBe('Everyone who may see accounts here');

    $shared = bankLoan($this);
    expect(rows(proposed($this, 'settle_scheduled', ['day_id' => openDays($this, $shared)[0]['id'], 'account_id' => $box->id])['card'])['Who sees it'])->toBe('Others here see that it is paid, but not the amount or the account');

    $member = talkative($this, Role::ADMIN);
    $from = count($this->claude->requests);
    $this->claude->calls('list_scheduled')->calls('settle_scheduled', ['day_id' => $day])->calls('settle_scheduled', ['plan_id' => $id])->calls('save_plan', ['plan_id' => $id, 'payments' => 4])
        ->calls('delete_record', ['type' => 'scheduled', 'id' => $id])->says('You cannot.');
    expect(say($this, 'What repeats?', $member)['actions'])->toBe([])
        ->and(json_encode(array_slice($this->claude->requests, $from)))->not->toContain('Quiet one')->not->toContain('Hidden box')->toContain('Car loan');
});

it('offers plans only to who may make them, and while they are on', function () {
    expect(toolsFor($this))->toContain('save_plan', 'settle_scheduled')
        ->and(toolsFor($this, Role::VIEWER))->toContain('list_scheduled')->not->toContain('save_plan', 'settle_scheduled');
    Features::disable($this->workspace, 'planning', 'forecast', 'calendar', 'credit_cards', 'scheduled');
    expect(toolsFor($this))->not->toContain('save_plan')
        ->and(array_last($this->claude->requests)['system'][0]['text'])->toContain('`credit_cards`');
});

it('has every word of these cards in Arabic', function () {
    $visa = visaOf($this);
    $purchase = made($this, 'transactions', ['type' => 'expense', 'account_id' => $visa->id, 'amount' => egp(9000), 'description' => 'لابتوب']);
    [$loan, $circle] = [bankLoan($this), savingCircle($this)];
    api($this)->patchJson('/api/v1/me', ['locale' => 'ar']);
    $this->claude->callsAll([
        ['save_plan', ['kind' => 'loan', 'title' => 'قرض', 'account_id' => $this->cash->id, 'total' => '1000', 'payments' => 3, 'paid_before' => 1, 'next_on' => '2027-02-01', 'annual_rate' => '12', 'method' => 'flat']],
        ['save_plan', ['kind' => 'card_installment', 'title' => 'لابتوب', 'account_id' => $visa->id, 'purchase_id' => $purchase['id'], 'payments' => 3, 'next_on' => '2027-02-05', 'bank_fee' => '1']],
        ['save_plan', ['plan_id' => $circle['id'], 'turn' => 3]],
        ['settle_scheduled', ['day_id' => openDays($this, $loan)[0]['id']]],
        ['settle_scheduled', ['day_id' => openDays($this, $circle)[0]['id']]],
        ['settle_scheduled', ['plan_id' => $loan['id']]],
        ['delete_record', ['type' => 'scheduled', 'id' => $loan['id']]],
    ]);
    $actions = api($this)->withHeader('Accept-Language', 'ar')->postJson('/api/v1/assistant/conversations', ['text' => 'سجل'])->assertCreated()->json('data.messages.1.actions');
    expect($actions)->toHaveCount(7);
    foreach ($actions as $action) {
        expect(json_encode(Arr::only($action['card'], ['title', 'button', 'done', 'note', 'rows']), JSON_UNESCAPED_UNICODE))->not->toContain('assistant::');
    }
});
