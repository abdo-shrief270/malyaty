<?php

use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Arr;

require_once __DIR__.'/WorkHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-31 12:00:00');
    working($this);
});

it('prepares a project, saves nothing, and saves it on the tap', function () {
    $action = proposed($this, 'save_project', ['contact_id' => $this->client['id'], 'name' => 'Website', 'billing_type' => 'fixed', 'contract_amount' => '30000', 'budget' => '2000', 'starts_on' => '2027-01-01', 'notes' => 'In two languages']);
    expect($action['card'])->toMatchArray(['title' => 'New project', 'summary' => 'Website', 'amount' => egp(3000000), 'link' => null])
        ->and(rows($action['card']))->toBe(['Name' => 'Website', 'With' => 'Delta', 'How it is paid' => 'One price', 'Price' => egp(3000000), 'Planned to spend' => egp(200000), 'Starts' => '2027-01-01', 'Status' => 'Active', 'Notes' => 'In two languages'])
        ->and(read($this, 'projects'))->toBe([]);

    $link = confirm($this, $action['id'])->assertOk()->assertContract()->json('data.card.link');
    expect($link['type'])->toBe('project')->and(read($this, "projects/{$link['id']}"))->toMatchArray(['name' => 'Website', 'contract_amount' => egp(3000000)]);

    $change = proposed($this, 'save_project', ['project_id' => $link['id'], 'contract_amount' => '35000', 'status' => 'done', 'notes' => '']);
    expect($change['card']['title'])->toBe('Change this project')
        ->and(rows($change['card']))->toBe(['Price' => [egp(3000000), egp(3500000)], 'Status' => ['Active', 'Done'], 'Notes' => ['In two languages', null]]);
    confirm($this, $change['id'])->assertOk();
    expect(read($this, "projects/{$link['id']}"))->toMatchArray(['status' => 'done', 'notes' => null, 'contract_amount' => egp(3500000)]);
});

it('says that the first project by the hour switches time tracking on', function () {
    Features::disable($this->workspace, 'time_tracking', 'invoicing', 'projects');
    Features::enable($this->workspace, 'projects');
    $isOn = fn (): string => api($this)->getJson('/api/v1/me/capabilities')->json('modules.time_tracking.state');
    // One that somebody switched off stays off.
    $quiet = proposed($this, 'save_project', ['contact_id' => $this->client['id'], 'name' => 'Advice', 'billing_type' => 'hourly', 'hourly_rate' => '500']);
    expect(rows($quiet['card']))->toMatchArray(['How it is paid' => 'By the hour', 'Price of an hour' => egp(50000)])->not->toHaveKey('Also switches on');

    chatting($this);
    Features::enable($this->workspace, 'projects');
    $client = made($this, 'contacts', ['name' => 'Delta', 'is_client' => true]);
    $action = proposed($this, 'save_project', ['contact_id' => $client['id'], 'name' => 'Advice', 'billing_type' => 'hourly', 'hourly_rate' => '500']);
    expect(rows($action['card']))->toMatchArray(['Also switches on' => 'time_tracking'])->and($isOn())->not->toBe('enabled');
    confirm($this, $action['id'])->assertOk();
    expect($isOn())->toBe('enabled');
});

it('adds, changes, asks for and removes stages', function () {
    $project = projectFor($this);
    $stages = fn (): array => array_map(fn (array $stage) => Arr::only($stage, ['title', 'status']), read($this, "projects/{$project['id']}")['milestones']);

    $new = proposed($this, 'save_stages', ['project_id' => $project['id'], 'stages' => [['title' => 'Design', 'amount' => '1000', 'due_on' => '2027-01-15'], ['title' => 'Build', 'amount' => '2000']]]);
    expect($new['card'])->toMatchArray(['title' => 'Stages of the project', 'summary' => 'Website', 'amount' => null, 'note' => null])
        ->and(array_map(fn (array $row) => [$row['label'], $row['value']], $new['card']['rows']))->toBe([
            ['Project', 'Website'], ['Stage', 'Design'], ['Price', egp(100000)], ['Due on', '2027-01-15'], ['Stage', 'Build'], ['Price', egp(200000)],
        ])->and($stages())->toBe([]);
    confirm($this, $new['id'])->assertOk();
    [$design, $build] = read($this, "projects/{$project['id']}")['milestones'];

    $ask = proposed($this, 'save_stages', ['project_id' => $project['id'], 'stages' => [['stage_id' => $design['id'], 'title' => 'The design', 'step' => 'ask'], ['stage_id' => $build['id'], 'step' => 'remove']]]);
    expect($ask['card'])->toMatchArray(['is_danger' => false, 'note' => 'The client owes you this from now on. It is income once it is paid.'])
        ->and(array_map(fn (array $row) => [$row['label'], $row['was'], $row['value']], $ask['card']['rows']))->toBe([
            ['Project', null, 'Website'], ['Stage', 'Design', 'The design'], ['Now', 'Planned', 'Waiting to be paid'],
            ['Stage', null, 'Build'], ['Price', null, egp(200000)], ['Now', 'Planned', 'Deleted'],
        ])
        ->and($stages())->toHaveCount(2)->and(read($this, 'dues'))->toBe([]);
    confirm($this, $ask['id'])->assertOk();
    expect($stages())->toBe([['title' => 'The design', 'status' => 'due']])->and(read($this, 'dues'))->toHaveCount(1);

    $back = proposed($this, 'save_stages', ['project_id' => $project['id'], 'stages' => [['stage_id' => $design['id'], 'step' => 'take_back']]]);
    expect($back['card']['amount'])->toBe(egp(100000))->and(rows($back['card']))->toMatchArray(['Now' => ['Waiting to be paid', 'Planned']]);
    confirm($this, $back['id'])->assertOk();

    $remove = proposed($this, 'save_stages', ['project_id' => $project['id'], 'stages' => [['stage_id' => $design['id'], 'step' => 'remove']]]);
    expect($remove['card'])->toMatchArray(['title' => 'Delete from the project?', 'is_danger' => true, 'note' => 'It is deleted for good.']);
    confirm($this, $remove['id'])->assertOk();
    expect($stages())->toBe([]);
});

it('tells Claude what is wrong with stages', function () {
    $project = projectFor($this);
    $stage = made($this, "projects/{$project['id']}/milestones", ['title' => 'Design', 'amount' => egp(5)]);
    foreach ([[], ['Design'], [['stage_id' => $project['id'], 'title' => 'x']], [['stage_id' => $stage['id'], 'title' => 'Design']], [['stage_id' => $stage['id'], 'step' => 'finish']], [['step' => 'remove']]] as $stages) {
        expect(toldClaude($this, 'save_stages', ['project_id' => $project['id'], 'stages' => $stages])['code'])->toBeIn(['invalid_input', 'validation_failed']);
    }
    expect(read($this, "projects/{$project['id']}")['milestones'])->toHaveCount(1);
});

it('tells Claude about projects, what they earned and what is left to ask for', function () {
    $project = projectFor($this, ['contract_amount' => egp(3000000)]);
    api($this)->postJson('/api/v1/transactions', ['type' => 'income', 'account_id' => $this->cash->id, 'amount' => egp(50000), 'lines' => [['project_id' => $project['id']]]])->assertCreated();
    made($this, 'invoices', ['project_id' => $project['id'], 'items' => [['description' => 'Start', 'unit_amount' => egp(1000000)]]]);
    $invoice = read($this, 'invoices')[0];
    api($this)->postJson("/api/v1/invoices/{$invoice['id']}/issue")->assertOk();

    $list = toldClaude($this, 'list_projects', ['contact_id' => $this->client['id']]);
    expect($list['data'][0])->toMatchArray(['name' => 'Website', 'left_to_ask_for' => '20000.00 EGP'])->and($list['earned'])->toMatchArray(['income' => '500.00 EGP', 'profit' => '500.00 EGP', 'open' => '10000.00 EGP'])
        ->and(toldClaude($this, 'list_projects', ['status' => 'done']))->not->toHaveKey('earned');

    made($this, "projects/{$project['id']}/milestones", ['title' => 'Design', 'amount' => egp(70000)]);
    $one = toldClaude($this, 'list_projects', ['project_id' => $project['id']]);
    expect($one['data'])->toMatchArray(['left_to_ask_for' => '700.00 EGP'])->and($one['data']['milestones'][0])->toMatchArray(['title' => 'Design', 'status' => 'planned'])
        ->and($one['earned']['income'])->toBe('500.00 EGP');
});

it('puts a transaction on a project, and only while projects are on', function () {
    $project = projectFor($this);
    $other = projectFor($this, ['name' => 'App']);
    $paid = proposed($this, 'record_transaction', ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '50', 'description' => 'Fonts', 'project_id' => $project['id']]);
    expect(rows($paid['card']))->toBe(['From' => 'Cash', 'For' => 'Fonts', 'Date' => '2026-12-31', 'Project' => 'Website']);
    $id = confirm($this, $paid['id'])->assertOk()->json('data.card.link.id');

    $move = proposed($this, 'change_transaction', ['transaction_id' => $id, 'project_id' => $other['id']]);
    expect(rows($move['card']))->toBe(['Project' => ['Website', 'App']]);
    confirm($this, $move['id'])->assertOk();
    $category = array_find(read($this, 'categories'), fn (array $one) => $one['kind'] === 'expense');
    $sort = proposed($this, 'change_transaction', ['transaction_id' => $id, 'category_id' => $category['id']]);
    confirm($this, $sort['id'])->assertOk();
    // The other category left the project alone.
    expect(read($this, "transactions/{$id}")['lines'][0])->toMatchArray(['project_id' => $other['id'], 'amount' => egp(5000)]);
    $off = proposed($this, 'change_transaction', ['transaction_id' => $id, 'project_id' => '']);
    expect(rows($off['card']))->toBe(['Project' => ['App', null]]);

    $hasField = fn (): array => array_map(fn (array $tool): bool => isset($tool['input_schema']['properties']['project_id']), array_column(array_filter(array_last($this->claude->requests)['tools'], fn (array $tool) => str_ends_with($tool['name'], 'd_transaction') || $tool['name'] === 'change_transaction'), null, 'name'));
    expect($hasField())->toBe(['record_transaction' => true, 'change_transaction' => true]);
    Features::disable($this->workspace, 'time_tracking', 'invoicing', 'projects');
    toolsFor($this);
    expect($hasField())->toBe(['record_transaction' => false, 'change_transaction' => false]);
});

it('shows what becomes of the stages with another currency, and with the project', function () {
    $project = projectFor($this, ['contract_amount' => egp(300000)]);
    foreach (['Design' => 100000, 'Build' => 200050] as $title => $amount) {
        made($this, "projects/{$project['id']}/milestones", ['title' => $title, 'amount' => egp($amount)]);
    }
    $lines = fn (array $card): array => array_map(fn (array $row): array => [$row['label'], $row['was'], $row['value']], $card['rows']);
    $kwd = fn (int $amount): array => ['amount' => $amount, 'currency' => 'KWD'];

    $change = proposed($this, 'save_project', ['project_id' => $project['id'], 'currency' => 'KWD']);
    expect($lines($change['card']))->toBe([
        ['Currency', 'EGP', 'KWD'], ['Price', egp(300000), $kwd(3000000)],
        ['Stage', null, 'Design'], ['Price', egp(100000), $kwd(1000000)], ['Stage', null, 'Build'], ['Price', egp(200050), $kwd(2000500)],
    ]);

    // One more stage since: it is shown before it is changed too.
    made($this, "projects/{$project['id']}/milestones", ['title' => 'Test', 'amount' => egp(100)]);
    confirm($this, $change['id'])->assertApiError(409, 'assistant_action_changed');
    confirm($this, $change['id'])->assertOk();
    expect(array_column(read($this, "projects/{$project['id']}")['milestones'], 'amount'))->toBe([$kwd(1000000), $kwd(2000500), $kwd(1000)]);

    $delete = proposed($this, 'delete_record', ['type' => 'project', 'id' => $project['id']]);
    expect($delete['card'])->toMatchArray(['button' => 'Delete', 'done' => 'Deleted', 'note' => 'It is deleted for good, with its stages.'])->and($lines($delete['card']))->toBe([
        ['Name', null, 'Website'], ['With', null, 'Delta'],
        ['Stage', null, 'Design'], ['Price', null, $kwd(1000000)], ['Stage', null, 'Build'], ['Price', null, $kwd(2000500)], ['Stage', null, 'Test'], ['Price', null, $kwd(1000)],
    ]);
});

it('says that paying what is owed for a stage pays the stage', function () {
    $project = projectFor($this);
    $stage = made($this, "projects/{$project['id']}/milestones", ['title' => 'Design', 'amount' => egp(100000)]);
    $due = made($this, "projects/{$project['id']}/milestones/{$stage['id']}/due", [])['due_id'];

    $part = proposed($this, 'settle_due', ['due_id' => $due, 'account_id' => $this->cash->id, 'amount' => '400']);
    expect(rows($part['card']))->not->toHaveKey('Status of the stage');
    $paid = proposed($this, 'settle_due', ['due_id' => $due, 'account_id' => $this->cash->id]);
    expect(rows($paid['card']))->toMatchArray(['Status of the stage' => ['Waiting to be paid', 'Paid']]);
});

it('deletes a project nothing is on', function () {
    $project = projectFor($this);
    $delete = proposed($this, 'delete_record', ['type' => 'project', 'id' => $project['id']]);
    expect($delete['card'])->toMatchArray(['title' => 'Delete this project?', 'is_danger' => true, 'note' => 'It is deleted for good.'])->and(rows($delete['card']))->toBe(['Name' => 'Website', 'With' => 'Delta'])
        ->and(read($this, 'projects'))->toHaveCount(1);
    confirm($this, $delete['id'])->assertOk();
    expect(read($this, 'projects'))->toBe([]);
});

it('offers work only to who may do it, and only while it is on', function () {
    $reads = ['list_projects', 'list_invoices', 'list_time'];
    $writes = ['save_project', 'save_stages', 'save_time', 'save_invoice', 'send_invoice', 'pay_invoice', 'cancel_invoice'];
    expect(toolsFor($this))->toContain(...$reads)->toContain(...$writes)
        ->and(toolsFor($this, Role::VIEWER))->toContain(...$reads)->and(array_intersect(toolsFor($this, Role::VIEWER), [...$writes, 'delete_record']))->toBe([]);

    Features::disable($this->workspace, 'time_tracking', 'invoicing', 'projects');
    expect(array_intersect(toolsFor($this), [...$reads, ...$writes]))->toBe([])
        ->and($this->claude->requests[0]['system'][0]['text'])->toContain('`projects`, `time_tracking`, `invoicing`');
});

it('neither offers nor does work of a feature that is paused for everybody', function () {
    $project = projectFor($this);
    $invoice = made($this, 'invoices', ['contact_id' => $this->client['id'], 'items' => [['description' => 'Logo', 'unit_amount' => egp(100000)]]]);
    $calls = [
        'projects' => ['list_projects' => [], 'save_project' => ['project_id' => $project['id'], 'name' => 'New'], 'save_stages' => ['project_id' => $project['id'], 'stages' => [['title' => 'x', 'amount' => '5']]],
            'record_transaction' => ['type' => 'expense', 'account_id' => $this->cash->id, 'amount' => '50', 'project_id' => $project['id']]],
        'time_tracking' => ['list_time' => [], 'save_time' => ['project_id' => $project['id'], 'minutes' => 120]],
        'invoicing' => ['list_invoices' => [], 'save_invoice' => ['invoice_id' => $invoice['id'], 'issue' => true], 'send_invoice' => ['invoice_id' => $invoice['id']],
            'pay_invoice' => ['invoice_id' => $invoice['id'], 'account_id' => $this->cash->id], 'cancel_invoice' => ['invoice_id' => $invoice['id']]],
    ];
    foreach ($calls as $module => $tools) {
        ModulePause::query()->create(['module_key' => $module, 'message_en' => 'Back at noon', 'paused_at' => now()]);
    }
    app(WorkspaceEntitlements::class)->forget();

    expect(array_intersect(toolsFor($this), array_diff(array_merge(...array_map(array_keys(...), array_values($calls))), ['record_transaction'])))->toBe([]);
    $fields = array_column(array_last($this->claude->requests)['tools'], 'input_schema', 'name');
    expect($fields['record_transaction']['properties'])->not->toHaveKey('project_id')->and($fields['change_transaction']['properties'])->not->toHaveKey('project_id');
    foreach (array_merge(...array_values($calls)) as $tool => $input) {
        expect(toldClaude($this, $tool, $input))->toMatchArray(['code' => 'module_paused', 'message' => 'Back at noon'], $tool);
    }
    foreach (['project' => $project['id'], 'invoice' => $invoice['id']] as $type => $id) {
        expect(toldClaude($this, 'delete_record', ['type' => $type, 'id' => $id])['code'])->toBe('module_paused');
    }
    expect(Tenants::within($this->workspace, fn () => ProposedAction::query()->count()))->toBe(0)->and(transactionsOf($this))->toBe(0);
});

it('has every word in both languages', function () {
    [$ar, $en] = array_map(fn (string $locale): array => array_keys(Arr::dot(require __DIR__."/../lang/{$locale}/cards.php")), ['ar', 'en']);
    expect(array_diff($ar, $en))->toBe([])->and(array_diff($en, $ar))->toBe([]);
});
