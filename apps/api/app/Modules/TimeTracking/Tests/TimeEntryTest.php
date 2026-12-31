<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    // A Sunday, and in Cairo it is Monday already.
    Carbon::setTestNow('2026-12-20 22:30:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'time_tracking');
    $this->contact = contactOf($this->workspace, 'Nile Coffee');
    $this->project = projectOf($this->workspace, $this->contact, ['billing_type' => 'hourly', 'hourly_rate' => Money::of(40000, 'EGP')]);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->list = fn (array $filter = [], $user = null) => ($this->client)($user)->getJson('/api/v1/time-entries?'.http_build_query(['filter' => $filter]))->assertOk()->assertContract();
});

it('notes, shows, changes and deletes time', function () {
    $created = ($this->client)()->postJson('/api/v1/time-entries', ['project_id' => strtoupper($this->project->id), 'minutes' => 90, 'note' => 'Menu page'])->assertCreated()->assertContract();
    $id = $created->json('data.id');
    $owner = $this->workspace->owner;
    expect($created->json('data'))->toBe([
        'id' => $id, 'project' => ['id' => $this->project->id, 'name' => 'Website'], 'user' => ['id' => $owner->id, 'name' => $owner->name], 'worked_on' => '2026-12-21', 'minutes' => 90, 'note' => 'Menu page',
        'billable' => true, 'is_invoiced' => false, 'invoice' => null, 'can' => ['update' => true, 'delete' => true], 'created_at' => '2026-12-20T22:30:00Z',
    ]);
    ($this->client)()->getJson("/api/v1/time-entries/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));

    $other = projectOf($this->workspace, $this->contact, ['name' => 'App']);
    ($this->client)()->patchJson("/api/v1/time-entries/{$id}", ['project_id' => $other->id, 'worked_on' => '2026-12-01', 'minutes' => 1440, 'note' => null, 'billable' => false])->assertOk()->assertContract()
        ->assertJsonPath('data.project.name', 'App')->assertJsonPath('data.worked_on', '2026-12-01')->assertJsonPath('data.minutes', 1440)->assertJsonPath('data.billable', false);
    ($this->client)()->patchJson("/api/v1/time-entries/{$id}", [])->assertOk();
    ($this->client)()->deleteJson("/api/v1/time-entries/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->getJson("/api/v1/time-entries/{$id}")->assertApiError(404, 'not_found')->assertContract();
    $log = logOf($this->workspace, $id);
    expect($log->pluck('action')->all())->toBe(['time_entry.created', 'time_entry.updated', 'time_entry.deleted'])->and($log->toJson())->not->toContain('Menu');
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/time-entries', ['project_id' => $this->project->id, 'minutes' => 5, ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson('/api/v1/time-entries/'.timeOf($this->workspace, $this->project)->id, $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'no project' => [['project_id' => ''], 'project_id'],
    'a project that is not there' => [['project_id' => '01j00000000000000000000000'], 'project_id'],
    'no time' => [['minutes' => 0], 'minutes'],
    'more than a day' => [['minutes' => 1441], 'minutes'],
    'half a minute' => [['minutes' => 1.5], 'minutes'],
    'a text' => [['minutes' => '5'], 'minutes'],
    'tomorrow' => [['worked_on' => '2026-12-22'], 'worked_on'],
    'long ago' => [['worked_on' => '1800-01-01'], 'worked_on'],
    'a long note' => [['note' => str_repeat('x', 501)], 'note'],
]);

it('lists time with its totals', function () {
    $member = Tenants::member($this->workspace);
    $fixed = projectOf($this->workspace, $this->contact, ['name' => 'Logo']);
    Rates::feed('2026-12-19', ['EGP' => '50']);
    $dollars = projectOf($this->workspace, $this->contact, ['currency' => 'USD', 'hourly_rate' => Money::of(1000, 'USD')]);
    $a = timeOf($this->workspace, $this->project, 50, ['worked_on' => '2026-12-21']);
    $b = timeOf($this->workspace, $this->project, 100, ['worked_on' => '2026-12-18', 'is_billable' => false], $member);
    $c = timeOf($this->workspace, $fixed, 30, ['worked_on' => '2026-12-19'], $member);
    $d = timeOf($this->workspace, $dollars, 60, ['worked_on' => '2026-11-19']);

    $ids = fn (array $filter, $user = null) => ($this->list)($filter, $user)->json('data.*.id');
    expect($ids([]))->toBe([$a->id, $c->id, $b->id, $d->id])->and($ids([], $member))->toBe([$a->id, $c->id, $b->id, $d->id])
        ->and($ids(['project_id' => strtoupper($fixed->id)]))->toBe([$c->id])
        ->and($ids(['user_id' => $member->id]))->toBe([$c->id, $b->id])
        ->and($ids(['worked_on' => ['from' => '2026-12-18', 'to' => '2026-12-19']]))->toBe([$c->id, $b->id])
        ->and($ids(['billable' => 'false']))->toBe([$b->id])->and($ids(['billable' => '1', 'project_id' => $this->project->id]))->toBe([$a->id])
        ->and($ids(['invoiced' => 'true']))->toBe([])->and($ids(['invoiced' => 'false']))->toHaveCount(4);

    // 50 minutes are 0.83 hours of 400.00 pounds, an hour of 10.00 dollars is 500.00 pounds, and the logo has no price for an hour.
    expect(($this->list)()->json('meta.totals'))->toBe(['minutes' => 240, 'billable_minutes' => 140, 'not_invoiced_minutes' => 140, 'not_invoiced_worth' => money(33200 + 50000), 'is_converted' => true, 'unconverted_currencies' => []])
        ->and(($this->list)(['user_id' => $member->id])->json('meta.totals'))->toBe(['minutes' => 130, 'billable_minutes' => 30, 'not_invoiced_minutes' => 30, 'not_invoiced_worth' => money(0), 'is_converted' => false, 'unconverted_currencies' => []]);

    $seen = [];
    $cursor = '';
    do {
        $page = ($this->client)()->getJson("/api/v1/time-entries?limit=1&cursor={$cursor}")->assertOk()->assertContract();
        $seen = [...$seen, ...$page->json('data.*.id')];
    } while (($cursor = $page->json('meta.next_cursor')) !== null);
    expect($seen)->toBe([$a->id, $c->id, $b->id, $d->id]);
    foreach (['filter[project_id]=x', 'filter[user_id]=1', 'filter[billable]=maybe', 'filter[worked_on]=today', 'filter[worked_on][to]=2026-13-01', 'filter[invoiced][]=1', 'cursor=x'] as $query) {
        ($this->client)()->getJson("/api/v1/time-entries?{$query}")->assertStatus(422)->assertContract();
    }

    // The week starts on Saturday the 19th.
    $widget = array_column(($this->client)()->getJson('/api/v1/dashboard')->assertOk()->assertContract()->json('widgets'), 'data', 'key')['time_week'];
    expect($widget)->toBe(['from' => '2026-12-19', 'to' => '2026-12-21', 'minutes' => 80, 'not_invoiced_minutes' => 140]);
});

it('tells the project how long was worked on it, and to whom it may', function () {
    timeOf($this->workspace, $this->project, 90);
    timeOf($this->workspace, $this->project, 30, ['is_billable' => false]);
    $url = "/api/v1/projects/{$this->project->id}";
    ($this->client)()->getJson($url)->assertOk()->assertContract()->assertJsonPath('data.minutes', ['worked' => 120, 'billable' => 90]);
    ($this->client)()->getJson('/api/v1/projects')->assertOk()->assertContract()->assertJsonPath('data.0.minutes', ['worked' => 120, 'billable' => 90]);
    ($this->client)()->deleteJson($url)->assertApiError(409, 'project_in_use');

    $account = Accounts::make($this->workspace, [], 100);
    Transactions::income($this->workspace, $account, 1001, ['lines' => [['project_id' => $this->project->id]]]);
    ($this->client)()->getJson("{$url}/profitability")->assertOk()->assertContract()->assertJsonPath('data.minutes', ['worked' => 120, 'billable' => 90])->assertJsonPath('data.effective_hourly_rate', money(501));

    $partner = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Partner', ['projects.view', 'transactions.view']));
    ($this->client)($partner)->getJson($url)->assertOk()->assertJsonPath('data.minutes', null);
    ($this->client)($partner)->getJson("{$url}/profitability")->assertOk()->assertContract()->assertJsonPath('data.minutes', null)->assertJsonPath('data.effective_hourly_rate', null);
    Features::disable($this->workspace, 'time_tracking');
    ($this->client)()->getJson($url)->assertOk()->assertJsonPath('data.minutes', null);
    ($this->client)()->getJson('/api/v1/time-entries')->assertApiError(403, 'module_disabled');
    ($this->client)()->deleteJson($url)->assertApiError(409, 'project_in_use');
});

it('comes on with the first project by the hour, once', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($workspace, 'projects');
    $client = fn () => Tenants::as($this, $workspace->owner, $workspace);
    $contact = contactOf($workspace);
    $fixed = ['contact_id' => $contact->id, 'name' => 'X', 'billing_type' => 'fixed'];
    $hourly = ['billing_type' => 'hourly', 'hourly_rate' => money(100)];
    $id = $client()->postJson('/api/v1/projects', $fixed)->assertCreated()->assertJsonPath('meta.modules_enabled', [])->json('data.id');
    $client()->patchJson("/api/v1/projects/{$id}", $hourly)->assertOk()->assertContract()->assertJsonPath('meta.modules_enabled', ['time_tracking']);
    $client()->getJson('/api/v1/time-entries')->assertOk();
    // Somebody who switched it off keeps it off.
    Features::disable($workspace, 'time_tracking');
    $client()->postJson('/api/v1/projects', [...$fixed, ...$hourly])->assertCreated()->assertJsonPath('meta.modules_enabled', []);
    $client()->getJson('/api/v1/time-entries')->assertApiError(403, 'module_disabled');
});

it('keeps workspaces apart', function () {
    $id = timeOf($this->workspace, $this->project)->id;
    $other = Tenants::workspace();
    Features::enable($other, 'time_tracking');
    $stranger = fn () => Tenants::as($this, $other->owner, $other);
    expect($stranger()->getJson('/api/v1/time-entries')->assertOk()->json('data'))->toBe([]);
    foreach (['get', 'patch', 'delete'] as $method) {
        $stranger()->json($method, "/api/v1/time-entries/{$id}")->assertApiError(404, 'not_found');
    }
    $stranger()->postJson('/api/v1/time-entries', ['project_id' => $this->project->id, 'minutes' => 5])->assertValidationFailed(['project_id']);
    expect($stranger()->getJson("/api/v1/time-entries?filter[project_id]={$this->project->id}")->assertOk()->json('meta.totals.minutes'))->toBe(0);
});

it('asks for the rights, and reaches the own time without manage', function () {
    $member = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Worker', ['time_tracking.view', 'time_tracking.create', 'time_tracking.update', 'time_tracking.delete']));
    $owners = '/api/v1/time-entries/'.timeOf($this->workspace, $this->project)->id;
    $own = '/api/v1/time-entries/'.timeOf($this->workspace, $this->project, by: $member)->id;
    ($this->client)($member)->getJson($owners)->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false]);
    ($this->client)($member)->patchJson($owners, ['minutes' => 1])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($member)->deleteJson($owners)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)()->patchJson($own, ['minutes' => 1])->assertOk()->assertJsonPath('data.user.id', $member->id);
    ($this->client)($member)->deleteJson($own)->assertNoContent();

    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->client)($viewer)->postJson('/api/v1/time-entries', ['project_id' => $this->project->id, 'minutes' => 5])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($viewer)->patchJson($owners, ['minutes' => 1])->assertApiError(403, 'forbidden');
    ($this->client)($viewer)->deleteJson($owners)->assertApiError(403, 'forbidden');
    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'None', ['projects.view']));
    foreach ([$owners, '/api/v1/time-entries'] as $url) {
        ($this->client)($nobody)->getJson($url)->assertApiError(403, 'forbidden')->assertContract();
    }
    expect(Tenants::within($this->workspace, fn () => TimeEntry::query()->count()))->toBe(1);
});

it('tells what time is worth only to who may see the project', function () {
    $project = projectOf($this->workspace, data: ['hourly_rate' => Money::of(40000, 'EGP')]);
    timeOf($this->workspace, $project, 60);
    $reader = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Timekeeper', ['time_tracking.view']));
    $totals = fn ($user) => Tenants::as($this, $user, $this->workspace)->getJson('/api/v1/time-entries')->assertOk()->assertContract()->json('meta.totals');
    expect($totals($this->workspace->owner))->toMatchArray(['not_invoiced_minutes' => 60, 'not_invoiced_worth' => money(40000)])
        ->and($totals($reader))->toBe(['minutes' => 60, 'billable_minutes' => 60, 'not_invoiced_minutes' => 60, 'not_invoiced_worth' => null, 'is_converted' => false, 'unconverted_currencies' => []]);
});
