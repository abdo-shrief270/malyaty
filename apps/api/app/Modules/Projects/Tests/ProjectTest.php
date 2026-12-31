<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Projects\Models\Project;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'projects');
    $this->contact = contactOf($this->workspace, 'Nile Coffee');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->data = ['contact_id' => $this->contact->id, 'name' => 'Website', 'billing_type' => 'fixed'];
});

it('creates, shows, changes and deletes a project', function () {
    $created = ($this->client)()->postJson('/api/v1/projects', [...$this->data, 'contract_amount' => money(2000000), 'hourly_rate' => money(40000), 'starts_on' => '2026-12-01', 'notes' => 'By phone'])
        ->assertCreated()->assertContract()->assertJsonPath('meta.modules_enabled', []);
    $id = $created->json('data.id');
    $zero = money(0);
    expect($created->json('data'))->toBe([
        'id' => $id, 'name' => 'Website', 'contact' => ['id' => $this->contact->id, 'name' => 'Nile Coffee'], 'status' => 'active', 'billing_type' => 'fixed', 'currency' => 'EGP',
        'contract_amount' => money(2000000), 'hourly_rate' => money(40000), 'budget' => null, 'starts_on' => '2026-12-01', 'ends_on' => null, 'notes' => 'By phone',
        'amounts' => ['billed' => $zero, 'paid' => $zero, 'open' => $zero, 'overdue' => $zero, 'planned' => $zero], 'milestone_counts' => ['total' => 0, 'paid' => 0], 'minutes' => null,
        'is_billed' => false, 'milestones' => [], 'can' => ['update' => true, 'delete' => true], 'created_at' => '2026-12-20T10:00:00Z',
    ]);
    ($this->client)()->getJson("/api/v1/projects/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));

    $other = contactOf($this->workspace, 'Mona');
    ($this->client)()->patchJson("/api/v1/projects/{$id}", ['contact_id' => strtoupper($other->id), 'name' => 'App', 'status' => 'paused', 'contract_amount' => null, 'budget' => money(500), 'ends_on' => '2027-01-31', 'notes' => null])
        ->assertOk()->assertContract()->assertJsonPath('data.contact.name', 'Mona')->assertJsonPath('data.status', 'paused')->assertJsonPath('data.contract_amount', null)->assertJsonPath('data.budget', money(500));
    $log = logOf($this->workspace, $id);
    expect($log->pluck('action')->all())->toBe(['project.created', 'project.updated'])
        ->and($log[1]->changes)->toMatchArray(['status' => ['old' => 'active', 'new' => 'paused'], 'also_changed' => ['notes']])
        ->and($log->toJson())->not->toContain('By phone');

    ($this->client)()->deleteJson("/api/v1/projects/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/projects/{$id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->patchJson("/api/v1/projects/{$id}", ['name' => 'X'])->assertApiError(404, 'not_found');
    ($this->client)()->deleteJson("/api/v1/projects/{$id}")->assertApiError(404, 'not_found');
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/projects', [...$this->data, ...$data])->assertValidationFailed([$field])->assertContract();
    expect(Tenants::within($this->workspace, fn () => Project::query()->count()))->toBe(0);
    $id = projectOf($this->workspace, $this->contact)->id;
    ($this->client)()->patchJson("/api/v1/projects/{$id}", $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'no contact' => [['contact_id' => null], 'contact_id'],
    'a contact that is not there' => [['contact_id' => '01j00000000000000000000000'], 'contact_id'],
    'an empty name' => [['name' => ''], 'name'],
    'a name on two lines' => [['name' => "A\nB"], 'name'],
    'a status that is none' => [['status' => 'late'], 'status'],
    'a way of billing that is none' => [['billing_type' => 'monthly'], 'billing_type'],
    'a currency that is none' => [['currency' => 'XXX'], 'currency'],
    'a price of nothing' => [['contract_amount' => ['amount' => 0, 'currency' => 'EGP']], 'contract_amount'],
    'a price beyond all bounds' => [['contract_amount' => ['amount' => 1000000000000000, 'currency' => 'EGP']], 'contract_amount.amount'],
    'a price with decimals' => [['budget' => ['amount' => 1.5, 'currency' => 'EGP']], 'budget'],
    'a price in another currency' => [['contract_amount' => ['amount' => 5, 'currency' => 'USD']], 'contract_amount'],
    'hours without a rate' => [['billing_type' => 'hourly'], 'hourly_rate'],
    'hours with a price' => [['billing_type' => 'hourly', 'hourly_rate' => ['amount' => 5, 'currency' => 'EGP'], 'contract_amount' => ['amount' => 5, 'currency' => 'EGP']], 'contract_amount'],
    'an end before the start' => [['starts_on' => '2026-02-02', 'ends_on' => '2026-02-01'], 'ends_on'],
    'a day that is none' => [['starts_on' => '2026-02-30'], 'starts_on'],
]);

it('drops the price of a project that turns to hours, and takes no archived client', function () {
    $project = projectOf($this->workspace, $this->contact, ['contract' => null]);
    ($this->client)()->patchJson("/api/v1/projects/{$project->id}", ['contract_amount' => money(100)])->assertOk();
    ($this->client)()->patchJson("/api/v1/projects/{$project->id}", ['billing_type' => 'hourly', 'hourly_rate' => money(5)])->assertOk()->assertContract()->assertJsonPath('data.contract_amount', null);

    $archived = contactOf($this->workspace, 'Gone', ['is_archived' => true]);
    ($this->client)()->patchJson("/api/v1/projects/{$project->id}", ['contact_id' => $archived->id])->assertValidationFailed(['contact_id']);
    // The one it has may be archived.
    ($this->client)()->patchJson("/api/v1/contacts/{$this->contact->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->patchJson("/api/v1/projects/{$project->id}", ['contact_id' => $this->contact->id, 'name' => 'Same'])->assertOk();
    ($this->client)()->deleteJson("/api/v1/contacts/{$this->contact->id}")->assertApiError(409, 'contact_in_use');
});

it('keeps the figures in another currency until something is billed', function () {
    $project = projectOf($this->workspace, $this->contact);
    $milestone = milestoneOf($this->workspace, $project, 50000);
    $url = "/api/v1/projects/{$project->id}";
    ($this->client)()->patchJson($url, ['contract_amount' => money(200000), 'budget' => money(5000)])->assertOk();
    ($this->client)()->patchJson($url, ['currency' => 'KWD', 'budget' => money(7, 'KWD')])->assertOk()->assertContract()
        ->assertJsonPath('data.contract_amount', money(2000000, 'KWD'))->assertJsonPath('data.budget', money(7, 'KWD'))->assertJsonPath('data.milestones.0.amount', money(500000, 'KWD'));
    ($this->client)()->patchJson($url, ['currency' => 'JPY'])->assertValidationFailed(['budget'])->assertContract();

    ($this->client)()->postJson("{$url}/milestones/{$milestone->id}/due")->assertOk();
    foreach ([['currency' => 'EGP'], ['contact_id' => contactOf($this->workspace, 'Mona')->id]] as $change) {
        ($this->client)()->patchJson($url, $change)->assertApiError(409, 'project_is_billed')->assertContract();
    }
    ($this->client)()->patchJson($url, ['currency' => 'KWD', 'contact_id' => $this->contact->id, 'name' => 'Still fine'])->assertOk()->assertJsonPath('data.is_billed', true);
    ($this->client)()->postJson("{$url}/milestones/{$milestone->id}/undo")->assertOk();
    ($this->client)()->patchJson($url, ['currency' => 'EGP'])->assertOk()->assertJsonPath('data.is_billed', false);
});

it('does not delete a project that something points at', function (Closure $use) {
    $project = projectOf($this->workspace, $this->contact);
    $use = $use->bindTo($this)($project);
    ($this->client)()->deleteJson("/api/v1/projects/{$project->id}")->assertApiError(409, 'project_in_use')->assertContract();
})->with([
    'a private expense of somebody else' => [function (Project $project) {
        $member = Tenants::member($this->workspace);
        $account = Accounts::make($this->workspace, ['visibility' => 'private'], 1000, $member);
        Transactions::expense($this->workspace, $account, 10, ['lines' => [['project_id' => $project->id]]], $member);
    }],
    'a milestone that is owed' => [fn (Project $project) => milestoneOf($this->workspace, $project, isDue: true)],
    'an amount that was owed' => [function (Project $project) {
        $milestone = milestoneOf($this->workspace, $project, isDue: true);
        ($this->client)()->postJson("/api/v1/projects/{$project->id}/milestones/{$milestone->id}/undo")->assertOk();
    }],
]);

it('lists projects with what is billed, paid and open', function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $website = projectOf($this->workspace, $this->contact);
    $app = projectOf($this->workspace, contactOf($this->workspace, 'منى'), ['name' => 'Mobile app', 'status' => 'lead']);
    milestoneOf($this->workspace, $website, 700);
    milestoneOf($this->workspace, $website, 10000, ['due_on' => '2026-12-01'], isDue: true);
    $due = milestoneOf($this->workspace, $website, 5000, ['due_on' => '2027-01-01'], isDue: true)->due_id;
    $account = Accounts::make($this->workspace);
    ($this->client)()->postJson("/api/v1/dues/{$due}/settle", ['account_id' => $account->id])->assertCreated();

    $list = fn (array $query = []) => ($this->client)()->getJson('/api/v1/projects?'.http_build_query($query))->assertOk()->assertContract();
    $all = $list();
    expect($all->json('data.*.id'))->toBe([$app->id, $website->id])
        ->and($all->json('data.1.amounts'))->toBe(['billed' => money(15000), 'paid' => money(5000), 'open' => money(10000), 'overdue' => money(10000), 'planned' => money(700)])
        ->and($all->json('data.1.milestone_counts'))->toBe(['total' => 3, 'paid' => 1])
        ->and($all->json('data.0.amounts.billed'))->toBe(money(0))->and($all->json('data.0'))->not->toHaveKey('milestones');
    foreach ([
        [['status' => 'active,done'], [$website->id]], [['status' => 'lead'], [$app->id]], [['contact_id' => strtoupper($this->contact->id)], [$website->id]],
        [['search' => 'MOBILE'], [$app->id]], [['search' => 'منَى'], [$app->id]], [['search' => 'nile'], [$website->id]], [['search' => '%'], []],
    ] as [$filter, $ids]) {
        expect($list(['filter' => $filter])->json('data.*.id'))->toBe($ids);
    }
    $page = $list(['limit' => 1]);
    expect($list(['limit' => 1, 'cursor' => $page->json('meta.next_cursor')])->json('data.*.id'))->toBe([$website->id]);
    foreach (['filter[status]=late', 'filter[contact_id]=x', 'filter=x', 'cursor=x', 'filter[status][]=active'] as $query) {
        ($this->client)()->getJson("/api/v1/projects?{$query}")->assertStatus(422)->assertContract();
    }

    $widgets = ($this->client)()->getJson('/api/v1/dashboard')->assertOk()->assertContract()->json('widgets');
    expect(array_column(array_column($widgets, 'data', 'key')['projects_active']['data'], 'id'))->toBe([$website->id]);
});

it('keeps workspaces apart', function () {
    $project = projectOf($this->workspace, $this->contact);
    $milestone = milestoneOf($this->workspace, $project);
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'projects');
    $stranger = fn () => Tenants::as($this, $other->owner, $other);
    $url = "/api/v1/projects/{$project->id}";
    expect($stranger()->getJson('/api/v1/projects')->assertOk()->json('data'))->toBe([]);
    foreach ([['get', $url], ['patch', $url], ['delete', $url], ['get', "{$url}/profitability"], ['post', "{$url}/milestones/{$milestone->id}/due"], ['post', "{$url}/milestones/{$milestone->id}/undo"], ['delete', "{$url}/milestones/{$milestone->id}"]] as [$method, $path]) {
        $stranger()->json($method, $path)->assertApiError(404, 'not_found');
    }
    $stranger()->postJson("{$url}/milestones", ['title' => 'X', 'amount' => money(1)])->assertApiError(404, 'not_found');
    $stranger()->postJson('/api/v1/projects', $this->data)->assertValidationFailed(['contact_id']);
    // Nor is a milestone of one project one of another.
    $mine = projectOf($this->workspace, $this->contact);
    ($this->client)()->postJson("/api/v1/projects/{$mine->id}/milestones/{$milestone->id}/due")->assertApiError(404, 'not_found');
    // Its account pays nothing for a project of somebody else.
    $account = Accounts::make($other);
    $stranger()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $account->id, 'amount' => money(5), 'lines' => [['project_id' => $project->id]]])->assertValidationFailed(['lines.0.project_id']);
});

it('asks for the rights', function () {
    $project = projectOf($this->workspace, $this->contact);
    $milestone = milestoneOf($this->workspace, $project);
    $url = "/api/v1/projects/{$project->id}";
    $calls = [['post', '/api/v1/projects', $this->data], ['patch', $url, ['name' => 'X']], ['delete', $url, []], ['post', "{$url}/milestones", ['title' => 'X', 'amount' => money(1)]],
        ['patch', "{$url}/milestones/{$milestone->id}", ['title' => 'X']], ['delete', "{$url}/milestones/{$milestone->id}", []], ['post', "{$url}/milestones/{$milestone->id}/due", []], ['post', "{$url}/milestones/{$milestone->id}/undo", []]];
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->client)($viewer)->getJson($url)->assertOk()->assertContract()->assertJsonPath('data.can', ['update' => false, 'delete' => false])->assertJsonPath('data.milestones.0.can', ['update' => false, 'delete' => false, 'mark_due' => false, 'undo' => false]);
    foreach ($calls as [$method, $path, $data]) {
        ($this->client)($viewer)->json($method, $path, $data)->assertApiError(403, 'forbidden')->assertContract();
    }
    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'None', ['accounts.view']));
    foreach (['/api/v1/projects', $url, "{$url}/profitability", '/api/v1/projects/profitability'] as $path) {
        ($this->client)($nobody)->getJson($path)->assertApiError(403, 'forbidden')->assertContract();
    }
    // The numbers are made of transactions.
    $noMoney = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Projects', ['projects.view', 'projects.create', 'projects.update', 'projects.delete']));
    ($this->client)($noMoney)->getJson("{$url}/profitability")->assertApiError(403, 'forbidden');
    // Without `manage`, one's own only.
    ($this->client)($noMoney)->patchJson($url, ['name' => 'X'])->assertApiError(403, 'forbidden');
    $own = projectOf($this->workspace, $this->contact, by: $noMoney);
    ($this->client)($noMoney)->postJson("/api/v1/projects/{$own->id}/milestones", ['title' => 'X', 'amount' => money(1)])->assertCreated();

    Features::disable($this->workspace, 'projects');
    ($this->client)()->getJson($url)->assertApiError(403, 'module_disabled');
});

it('puts a project on the lines of a transaction, while the module is on', function () {
    $project = projectOf($this->workspace, $this->contact);
    $account = Accounts::make($this->workspace, [], 1000);
    $data = ['type' => 'expense', 'account_id' => $account->id, 'amount' => money(10), 'lines' => [['project_id' => strtoupper($project->id)]]];
    $id = ($this->client)()->postJson('/api/v1/transactions', $data)->assertCreated()->assertJsonPath('data.lines.0.project_id', $project->id)->json('data.id');
    ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertJsonPath('fields', fn (array $fields) => $fields['transaction.project'] === true);

    Features::disable($this->workspace, 'projects');
    ($this->client)()->postJson('/api/v1/transactions', $data)->assertValidationFailed(['lines.0.project_id']);
    ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertJsonPath('fields', fn (array $fields) => $fields['transaction.project'] === false);
    // It keeps the one it has.
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['description' => 'Kept'])->assertOk()->assertJsonPath('data.lines.0.project_id', $project->id);
});
