<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Assistant\Support\CurrencyWords;
use App\Modules\Assistant\Support\Figures;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\InsightInstructions;
use App\Modules\Assistant\Support\ModelView;
use App\Modules\Assistant\Support\MonthFacts;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Auth\Models\User;
use App\Modules\CostCenters\Events\AssetReminderDue;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2027-01-10 12:00:00');
    working($this);
    Features::enable($this->workspace, 'cost_centers');
    $this->car = made($this, 'cost-centers', ['type' => 'vehicle', 'name' => 'Nissan']);
    $this->log = fn (array $data): array => made($this, "cost-centers/{$this->car['id']}/logs", $data);
    $this->remind = fn (array $data): array => made($this, "cost-centers/{$this->car['id']}/reminders", ['title' => 'Oil change', ...$data]);
    $this->logs = fn (): array => read($this, "cost-centers/{$this->car['id']}/logs");
    $this->reminders = fn (): array => read($this, "cost-centers/{$this->car['id']}/reminders");
    $this->of = ['cost_center_id' => $this->car['id']];
    $this->agreed = function (string|object $role = Role::MEMBER): User {
        $user = Tenants::member($this->workspace, $role);
        DB::table('ai_consents')->insert(['id' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'version' => config('ai.consent_version'), 'agreed_at' => now()]);

        return $user;
    };
});

it('adds a car, changes it and puts it away', function () {
    $action = proposed($this, 'save_asset', ['type' => 'vehicle', 'name' => 'Elantra', 'model' => 'Hyundai 2020', 'plate' => 'س ص 123']);
    expect($action['card'])->toMatchArray(['title' => 'New car', 'icon' => 'car', 'summary' => 'Elantra', 'amount' => null, 'link' => null])
        ->and(rows($action['card']))->toBe(['Name' => 'Elantra', 'What it is' => 'Car', 'Model' => 'Hyundai 2020', 'Plate number' => 'س ص 123', 'Who sees it' => 'Everyone in the workspace'])
        ->and(read($this, 'cost-centers'))->toHaveCount(1);
    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('cost_center')->and(read($this, "cost-centers/{$link['id']}"))->toMatchArray(['name' => 'Elantra', 'model' => 'Hyundai 2020']);

    $change = proposed($this, 'save_asset', ['cost_center_id' => $link['id'], 'name' => 'Our car', 'plate' => '', 'is_archived' => true]);
    expect($change['card']['note'])->toContain('its reminders rest')
        ->and(rows($change['card']))->toBe(['Name' => ['Elantra', 'Our car'], 'Plate number' => ['س ص 123', null], 'Put away' => ['No', 'Yes']]);
    confirm($this, $change['id'])->assertOk();
    expect(toldClaude($this, 'save_asset', ['cost_center_id' => $link['id'], 'name' => 'Our car'])['code'])->toBe('invalid_input')
        ->and(proposed($this, 'save_asset', ['type' => 'property', 'name' => 'Flat'])['card'])->toMatchArray(['title' => 'New thing with running costs', 'icon' => 'house']);
});

it('writes down fuel with its expense, in one tap', function () {
    Event::fake([AssetReminderDue::class]);
    ($this->log)(['odometer' => 52000, 'logged_on' => '2027-01-02']);
    ($this->remind)(['due_odometer' => 52300]);
    ($this->remind)(['title' => 'Tyres', 'due_odometer' => 90000]);
    $action = proposed($this, 'log_asset', [...$this->of, 'litres' => '40', 'is_full_tank' => true, 'odometer' => 52300, 'amount' => '600', 'account_id' => $this->cash->id]);
    expect($action['card'])->toMatchArray(['title' => 'Fuel', 'icon' => 'fuel', 'summary' => 'Nissan', 'amount' => egp(60000), 'note' => 'This is also recorded as an expense in the account.'])
        ->and(rows($action['card']))->toBe(['Belongs to' => 'Nissan', 'From' => 'Cash', 'Category' => 'Fuel', 'Litres' => '40', 'The tank was full' => 'Yes', 'Odometer, km' => '52,300', 'Date' => '2027-01-10',
            'Who sees it' => 'Everyone in the workspace', 'To remember' => 'Oil change', 'Now' => ['Later', 'Due now']])
        ->and(($this->logs)())->toHaveCount(1)->and(transactionsOf($this))->toBe(0);
    $this->travelTo('2027-01-11 12:00:00');

    // The day is that of the card, not of the tap.
    expect(confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link'))->toBe(['type' => 'cost_center', 'id' => $this->car['id']])
        ->and(($this->logs)()[0])->toMatchArray(['odometer' => 52300, 'fuel_liters' => '40', 'is_full_tank' => true, 'logged_on' => '2027-01-10'])
        ->and(($this->logs)()[0]['expense']['amount'])->toBe(egp(60000))->and(transactionsOf($this))->toBe(1);
    Event::assertNotDispatched(AssetReminderDue::class);

    // The app says what is wrong with an odometer.
    expect(toldClaude($this, 'log_asset', [...$this->of, 'odometer' => 51000])['details'])->toHaveKey('neighbour')
        ->and(toldClaude($this, 'log_asset', [...$this->of, 'litres' => '5', 'amount' => '5'])['code'])->toBe('invalid_input');
});

it('writes down a service and a reading, and an expense that is there already', function () {
    $repairs = array_find(read($this, 'categories'), fn (array $one) => $one['kind'] === 'expense' && $one['name'] !== 'Fuel');
    $service = proposed($this, 'log_asset', [...$this->of, 'odometer' => 60000, 'amount' => '1200', 'account_id' => $this->cash->id, 'category_id' => $repairs['id'], 'note' => 'New brakes']);
    expect($service['card'])->toMatchArray(['title' => 'Cost and odometer', 'icon' => 'wrench'])
        ->and(rows($service['card']))->toMatchArray(['Category' => $repairs['name'], 'Odometer, km' => '60,000', 'Note' => 'New brakes']);
    $reading = proposed($this, 'log_asset', [...$this->of, 'odometer' => 60000]);
    expect($reading['card'])->toMatchArray(['title' => 'Odometer', 'amount' => null, 'note' => 'This records no money.']);

    $paid = made($this, 'transactions', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => egp(60000), 'description' => 'Petrol', 'occurred_on' => '2027-01-08']);
    $fuel = proposed($this, 'log_asset', [...$this->of, 'litres' => '41.5', 'transaction_id' => $paid['id']]);
    expect($fuel['card'])->toMatchArray(['amount' => egp(60000), 'note' => 'The expense is recorded already. No money is recorded again.'])
        ->and(rows($fuel['card']))->toMatchArray(['For' => 'Petrol', 'Litres' => '41.50', 'Date' => '2027-01-08']);
    confirm($this, $fuel['id'])->assertOk();
    expect(transactionsOf($this))->toBe(1)->and(read($this, "transactions/{$paid['id']}")['lines'][0]['cost_center_id'])->toBe($this->car['id'])
        ->and(toldClaude($this, 'log_asset', [...$this->of, 'litres' => '4', 'transaction_id' => $paid['id']])['code'])->toBe('transaction_has_log');
});

it('corrects an entry and deletes it, with its expense when that is asked for', function () {
    ($this->remind)(['due_odometer' => 53000]);
    $log = ($this->log)(['odometer' => 53000, 'fuel_liters' => '40', 'amount' => egp(60000), 'account_id' => $this->cash->id]);
    $change = proposed($this, 'log_asset', [...$this->of, 'log_id' => $log['id'], 'odometer' => 52300, 'litres' => '41']);
    expect($change['card'])->toMatchArray(['title' => 'Change this entry', 'note' => 'Its expense stays as it is.'])
        ->and(rows($change['card']))->toBe(['Litres' => ['40', '41'], 'Odometer, km' => ['53,000', '52,300'], 'To remember' => 'Oil change', 'Now' => ['Due now', 'Later']]);
    confirm($this, $change['id'])->assertOk();
    expect(toldClaude($this, 'log_asset', [...$this->of, 'log_id' => $log['id'], 'amount' => '5', 'account_id' => $this->cash->id])['message'])->toContain('`change_transaction`')
        ->and(toldClaude($this, 'log_asset', [...$this->of, 'log_id' => $log['id'], 'odometer' => 52300])['code'])->toBe('invalid_input')
        ->and(toldClaude($this, 'log_asset', [...$this->of, 'log_id' => $this->car['id'], 'odometer' => 1])['code'])->toBe('invalid_input');

    $input = ['type' => 'asset_log', 'id' => $log['id'], ...$this->of];
    expect(proposed($this, 'delete_record', $input)['card'])->toMatchArray(['title' => 'Delete this entry?', 'button' => 'Delete', 'is_danger' => true, 'amount' => null, 'note' => 'It is deleted for good. Its expense stays recorded.']);
    $delete = proposed($this, 'delete_record', [...$input, 'with_expense' => true]);
    expect($delete['card'])->toMatchArray(['amount' => egp(60000)])->and($delete['card']['note'])->toContain('marked as cancelled')
        ->and(rows($delete['card']))->toBe(['Belongs to' => 'Nissan', 'From' => 'Cash', 'For' => 'Nissan', 'Litres' => '41', 'Odometer, km' => '52,300', 'Date' => '2027-01-10'])
        ->and(($this->logs)())->toHaveCount(1);
    confirm($this, $delete['id'])->assertOk();
    expect(($this->logs)())->toBe([])->and(read($this, "transactions/{$log['expense']['transaction_id']}")['status'])->toBe('void');
});

it('remembers something, by day and by odometer', function () {
    expect(toldClaude($this, 'save_asset_reminder', [...$this->of, 'title' => 'Oil change', 'due_after_km' => 10000])['message'])->toContain('log_asset');
    ($this->log)(['odometer' => 52300]);
    $action = proposed($this, 'save_asset_reminder', [...$this->of, 'title' => 'Oil change', 'due_after_km' => 10000, 'repeat_km' => 10000, 'due_on' => '2027-07-10', 'repeat_months' => 6, 'amount' => '900']);
    expect($action['card'])->toMatchArray(['title' => 'Something to remember', 'icon' => 'bell', 'summary' => 'Oil change', 'amount' => null, 'note' => 'Whichever comes first counts. This records no money.'])
        ->and(rows($action['card']))->toBe(['What' => 'Oil change', 'Belongs to' => 'Nissan', 'On this day' => '2027-07-10', 'At this odometer, km' => '62,300', 'How often' => 'Every 6 months', 'Then again every, km' => '10,000',
            'What it may cost' => egp(90000), 'Who sees it' => 'Everyone in the workspace'])
        ->and(($this->reminders)())->toBe([]);
    confirm($this, $action['id'])->assertOk()->assertContract();
    $id = ($this->reminders)()[0]['id'];
    $one = [...$this->of, 'reminder_id' => $id];

    $change = proposed($this, 'save_asset_reminder', [...$one, 'title' => 'Oil and filter', 'repeat_km' => 0, 'due_at_km' => 0, 'amount' => '']);
    expect(rows($change['card']))->toBe(['Belongs to' => 'Nissan', 'What' => ['Oil change', 'Oil and filter'], 'At this odometer, km' => ['62,300', null], 'Then again every, km' => ['10,000', null], 'What it may cost' => [egp(90000), null]]);

    $later = proposed($this, 'save_asset_reminder', [...$one, 'put_off_until' => '2027-08-01']);
    expect($later['card']['title'])->toBe('Put it off')->and(rows($later['card']))->toBe(['Belongs to' => 'Nissan', 'Put off until' => '2027-08-01', 'Now' => ['Later', 'Put off']]);

    $done = proposed($this, 'save_asset_reminder', [...$one, 'done' => true, 'date' => '2027-01-10', 'odometer' => 60000]);
    expect($done['card'])->toMatchArray(['title' => 'It was done', 'note' => 'This records no money.'])
        ->and(rows($done['card']))->toMatchArray(['Date' => '2027-01-10', 'Odometer, km' => '60,000', 'Next time at, km' => ['62,300', '70,000']]);
    confirm($this, $done['id'])->assertOk();
    expect(($this->reminders)()[0])->toMatchArray(['last_done_odometer' => 60000, 'due_odometer' => 70000, 'due_on' => '2027-07-10', 'state' => 'coming']);
    foreach ([['done' => true, 'date' => '2027-01-10', 'odometer' => 60000], ['done' => true, 'title' => 'x'], []] as $nothing) {
        expect(toldClaude($this, 'save_asset_reminder', [...$one, ...$nothing])['code'])->toBe('invalid_input');
    }

    $delete = proposed($this, 'delete_record', ['type' => 'asset_reminder', 'id' => $id, ...$this->of]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this reminder?', 'summary' => 'Oil change', 'is_danger' => true]);
    confirm($this, $delete['id'])->assertOk();
    expect(($this->reminders)())->toBe([]);
});

it('marks one that does not repeat as done today, and deletes a car without a history', function () {
    $reminder = ($this->remind)(['title' => 'Licence', 'due_on' => '2027-01-05']);
    $done = proposed($this, 'save_asset_reminder', [...$this->of, 'reminder_id' => $reminder['id'], 'done' => true]);
    expect(rows($done['card']))->toBe(['Belongs to' => 'Nissan', 'Date' => '2027-01-10', 'Now' => ['Late', 'Done']]);
    confirm($this, $done['id'])->assertOk();

    expect(toldClaude($this, 'delete_record', ['type' => 'cost_center', 'id' => $this->car['id']])['code'])->toBe('cost_center_in_use');
    $flat = made($this, 'cost-centers', ['type' => 'property', 'name' => 'Flat']);
    $delete = proposed($this, 'delete_record', ['type' => 'cost_center', 'id' => $flat['id']]);
    expect($delete['card']['title'])->toBe('Delete this?')->and(rows($delete['card']))->toBe(['Name' => 'Flat']);
    confirm($this, $delete['id'])->assertOk();
    expect(read($this, 'cost-centers'))->toHaveCount(1);
});

it('knows which car a transaction is for', function () {
    $flat = made($this, 'cost-centers', ['type' => 'property', 'name' => 'Flat']);
    $wash = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '300', 'description' => 'Car wash', ...$this->of]);
    expect(rows($wash['card']))->toMatchArray(['Belongs to' => 'Nissan']);
    $id = confirm($this, $wash['id'])->assertOk()->json('data.card.link.id');
    expect(toldClaude($this, 'find_transactions', $this->of)['data'])->toHaveCount(1)->and(toldClaude($this, 'find_transactions', ['cost_center_id' => $flat['id']])['data'] ?? [])->toBe([])
        ->and(json_encode(array_last($this->claude->requests)['messages'][0]['content']))->toContain('assets')->toContain($flat['id']);

    expect(rows(proposed($this, 'change_transaction', ['transaction_id' => $id, 'cost_center_id' => ''])['card']))->toBe(['Belongs to' => ['Nissan', null]])
        ->and(rows(proposed($this, 'remove_transaction', ['transaction_id' => $id, 'reason' => 'Twice'])['card']))->toMatchArray(['Belongs to' => 'Nissan']);
    $move = proposed($this, 'change_transaction', ['transaction_id' => $id, 'cost_center_id' => $flat['id']]);
    confirm($this, $move['id'])->assertOk();
    expect(read($this, "transactions/{$id}")['lines'][0]['cost_center_id'])->toBe($flat['id']);
});

it('lists what each costs, each member from what they may see', function () {
    $flat = made($this, 'cost-centers', ['type' => 'property', 'name' => 'Flat']);
    $private = Accounts::make($this->workspace, ['name' => 'Secret', 'visibility' => 'private', 'currency' => 'EGP'], 500000);
    $spend = fn (string $account, int $amount, string $id): array => made($this, 'transactions', ['type' => 'expense', 'account_id' => $account, 'amount' => egp($amount), 'occurred_on' => '2027-01-03', 'lines' => [['cost_center_id' => $id]]]);
    $spend($this->cash->id, 30000, $this->car['id']);
    $spend($this->cash->id, 10000, $flat['id']);
    ($this->log)(['odometer' => 52000, 'fuel_liters' => '40', 'amount' => egp(60000), 'account_id' => $private->id]);
    ($this->remind)(['due_odometer' => 51000]);

    $list = toldClaude($this, 'list_assets');
    expect($list['cost_of_all'])->toBe('1000.00 EGP')->and($list['period'])->toBe(['from' => '2027-01-01', 'to' => '2027-12-31'])
        ->and(array_column($list['data'], 'cost', 'name'))->toBe(['Flat' => '100.00 EGP', 'Nissan' => '900.00 EGP'])
        ->and($list['data'][1]['reminders'])->toBe([['title' => 'Oil change', 'state' => 'late', 'due_at_km' => 51000, 'km_late' => 1000]]);
    $one = toldClaude($this, 'list_assets', [...$this->of, 'from' => '2027-01-01', 'to' => '2027-01-31']);
    expect($one)->toMatchArray(['cost' => '900.00 EGP'])->and($one['logs'][0]['expense']['amount'])->toBe('600.00 EGP')->and($one['reminders'][0])->toHaveKey('id');

    $other = ($this->agreed)();
    $this->claude->calls('list_assets', $this->of)->says('Here.');
    say($this, 'The car?', $other);
    $theirs = $this->claude->toolResult(count($this->claude->requests) - 1);
    expect($theirs['cost'])->toBe('300.00 EGP')->and($theirs['logs'][0])->not->toHaveKey('expense')->and(json_encode($theirs))->not->toContain('Secret')->not->toContain('600.00');
});

it('says what others see of an entry that was paid from a private account', function () {
    $private = Accounts::make($this->workspace, ['name' => 'Secret', 'visibility' => 'private', 'currency' => 'EGP'], 500000);
    $action = proposed($this, 'log_asset', [...$this->of, 'litres' => '40', 'amount' => '600', 'account_id' => $private->id]);
    expect(rows($action['card'])['Who sees it'])->toBe('Others here see the litres, the odometer, the day and the note, but not the money');
    confirm($this, $action['id'])->assertOk();

    // Somebody else deletes it and learns nothing of an expense.
    $admin = ($this->agreed)(Role::ADMIN);
    $this->claude->calls('delete_record', ['type' => 'asset_log', 'id' => ($this->logs)()[0]['id'], ...$this->of, 'with_expense' => true]);
    $card = say($this, 'Delete it', $admin)['actions'][0]['card'];
    expect($card)->toMatchArray(['amount' => null, 'note' => 'It is deleted for good.'])->and(json_encode($card))->not->toContain('Secret');

    // Who may record and not see what is recorded approves nothing they cannot see.
    $clerk = ($this->agreed)(Tenants::role($this->workspace, 'Clerk', ['assistant.view', 'accounts.view', 'transactions.create', 'cost_centers.view', 'cost_centers.create']));
    $this->claude->calls('log_asset', [...$this->of, 'litres' => '40', 'amount' => '600', 'account_id' => $this->cash->id])->says('That does not work.');
    expect(say($this, 'Filled up', $clerk)['actions'])->toBe([])->and($this->claude->toolResult(count($this->claude->requests) - 1)['message'])->toContain('may not see transactions');
});

it('attaches the photo of a receipt to the expense of the fuel', function () {
    Storage::fake('local');
    $send = fn (): array => api($this)->post('/api/v1/assistant/conversations', ['text' => 'Filled up', 'photo' => UploadedFile::fake()->image('pump.jpg', 60, 40)], ['Accept' => 'application/json'])->assertCreated()->json('data.messages.1');
    $this->claude->calls('log_asset', [...$this->of, 'litres' => '40', 'amount' => '600', 'account_id' => $this->cash->id, 'attach_photo' => true]);
    $action = $send()['actions'][0];
    expect(rows($action['card']))->toMatchArray(['Photo' => 'Attached']);
    confirm($this, $action['id'])->assertOk();
    expect(Tenants::within($this->workspace, fn () => Attachment::query()->pluck('attachable_id')->all()))->toBe([($this->logs)()[0]['expense']['transaction_id']]);

    $this->claude->calls('log_asset', [...$this->of, 'odometer' => 52300, 'attach_photo' => true])->says('Without the photo then.');
    expect($send()['actions'])->toBe([]);
});

it('names the car of a limit, and not a project', function () {
    $budget = made($this, 'budgets', ['scope_type' => 'cost_center', 'scope_id' => $this->car['id'], 'amount' => egp(200000)]);
    expect(toldClaude($this, 'list_budgets')['projects'][0])->toMatchArray(['name' => 'Nissan', 'planned' => '2000.00 EGP'])
        ->and(rows(proposed($this, 'delete_record', ['type' => 'budget', 'id' => $budget['id']])['card']))->toBe(['Belongs to' => 'Nissan']);
});

it('tells what each cost in the month and what is due soon', function () {
    $pay = fn (int $amount, string $day): array => made($this, 'transactions', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => egp($amount), 'occurred_on' => $day, 'lines' => [['cost_center_id' => $this->car['id']]]]);
    $pay(20000, '2026-12-05');
    $pay(30050, '2027-01-05');
    made($this, 'cost-centers', ['type' => 'property', 'name' => 'Flat']);
    ($this->log)(['odometer' => 59500]);
    ($this->remind)(['due_odometer' => 60000]);
    ($this->remind)(['title' => 'Licence', 'due_on' => '2027-01-07']);
    ($this->remind)(['title' => 'Tyres', 'due_on' => '2028-01-07']);
    $facts = fn (string $month, ?User $as = null): array => Tenants::within($this->workspace, fn () => app(MonthFacts::class)->of(InnerApi::for($as ?? $this->owner, $this->workspace), $month), $as ?? $this->owner);

    $raw = $facts('2027-01');
    expect(app(ModelView::class)->of($raw)['cars_and_things'])->toBe([['name' => 'Nissan', 'type' => 'vehicle', 'spent' => '300.50 EGP', 'before' => '200.00 EGP', 'change' => '+50%', 'reminders' => [
        ['title' => 'Licence', 'state' => 'late', 'due_on' => '2027-01-07', 'days_late' => 3],
        ['title' => 'Oil change', 'state' => 'coming', 'due_at_km' => 60000, 'km_left' => 500],
    ]]])->and(InsightInstructions::SYSTEM)->toContain('`cars_and_things`');
    $figures = new Figures($raw, app(SpokenMoney::class), app(CurrencyWords::class));
    expect($figures->allow('The oil change is due at 60000 km, in 500 km.'))->toBeTrue()->and($figures->allow('فاضل 500 كم على تغيير الزيت.'))->toBeTrue()
        ->and($figures->allow('The oil change is due in 700 km.'))->toBeFalse();

    // Long ago nothing of it was due.
    $this->travelTo('2027-06-10 12:00:00');
    expect($facts('2027-01')['cars_and_things'][0])->not->toHaveKey('reminders');
    Features::disable($this->workspace, 'cost_centers');
    expect($facts('2027-01')['cars_and_things'])->toBeNull();
});

it('offers cars only to who may write on them, and only while they are on', function () {
    $tools = ['save_asset', 'log_asset', 'save_asset_reminder'];
    $hasField = fn (): array => array_map(fn (string $name): bool => isset(array_column(array_last($this->claude->requests)['tools'], null, 'name')[$name]['input_schema']['properties']['cost_center_id']), ['record_transaction', 'change_transaction', 'find_transactions', 'delete_record']);
    expect(toolsFor($this))->toContain('list_assets', ...$tools)->and($hasField())->toBe([true, true, true, true]);
    expect(array_values(array_intersect(toolsFor($this, Role::VIEWER), ['list_assets', ...$tools])))->toBe(['list_assets']);
    Features::disable($this->workspace, 'cost_centers');
    expect(array_intersect(toolsFor($this), ['list_assets', ...$tools]))->toBe([])->and($hasField())->toBe([false, false, false, false])
        ->and(json_encode(array_last($this->claude->requests)['messages']))->not->toContain('Nissan');
});
