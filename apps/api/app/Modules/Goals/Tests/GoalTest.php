<?php

use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Goals\Events\GoalReached;
use App\Modules\Goals\Models\Goal;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'goals');
    $this->account = Accounts::make($this->workspace, ['name' => 'Savings']);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->data = ['name' => 'Car', 'target' => money(100000)];
    $this->raised = 0;
    Event::listen(GoalReached::class, function () {
        $this->raised++;
    });
});

it('makes, shows, changes and deletes a goal', function () {
    $created = ($this->client)()->postJson('/api/v1/goals', [...$this->data, 'target_on' => '2027-03-01', 'account_id' => strtoupper($this->account->id)])->assertCreated()->assertContract();
    $id = $created->json('data.id');
    expect($created->json('data'))->toBe([
        'id' => $id, 'name' => 'Car', 'status' => 'active', 'target' => money(100000), 'saved' => money(0), 'missing' => money(100000), 'percent' => 0,
        'target_on' => '2027-03-01', 'months_left' => 3, 'suggested_monthly' => money(25000), 'account' => ['id' => $this->account->id, 'name' => 'Savings'],
        'can' => ['update' => true, 'delete' => true, 'contribute' => true], 'created_at' => '2026-12-20T10:00:00Z',
    ]);
    ($this->client)()->getJson("/api/v1/goals/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));
    ($this->client)()->getJson('/api/v1/goals')->assertOk()->assertContract()->assertJsonPath('data', [$created->json('data')]);

    // Another currency while nothing was put in.
    ($this->client)()->patchJson("/api/v1/goals/{$id}", ['name' => 'Boat', 'target' => money(500, 'USD'), 'target_on' => null, 'account_id' => null])->assertOk()->assertContract()
        ->assertJsonPath('data.name', 'Boat')->assertJsonPath('data.saved', money(0, 'USD'))->assertJsonPath('data.account', null)->assertJsonPath('data.suggested_monthly', null);
    ($this->client)()->patchJson("/api/v1/goals/{$id}", ['name' => 'Boat'])->assertOk();
    expect(logOf($this->workspace, $id)->pluck('action')->all())->toBe(['goal.created', 'goal.updated']);

    ($this->client)()->deleteJson("/api/v1/goals/{$id}")->assertNoContent()->assertContract();
    foreach (['getJson', 'patchJson', 'deleteJson'] as $method) {
        ($this->client)()->{$method}("/api/v1/goals/{$id}")->assertApiError(404, 'not_found')->assertContract();
    }
    ($this->client)()->getJson("/api/v1/goals/{$id}/contributions")->assertApiError(404, 'not_found')->assertContract();
    expect(Tenants::within($this->workspace, fn () => Goal::query()->withTrashed()->count()))->toBe(1);
});

it('makes it once for the same key', function () {
    $post = fn (string $name) => ($this->client)()->withHeader('Idempotency-Key', 'one')->postJson('/api/v1/goals', [...$this->data, 'name' => $name]);
    $first = $post('Car')->assertCreated()->assertContract()->json();
    expect($post('Car')->assertCreated()->json())->toBe($first);
    $post('Boat')->assertApiError(422, 'idempotency_key_reused')->assertContract();
    ($this->client)()->getJson('/api/v1/goals')->assertOk()->assertJsonCount(1, 'data');
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/goals', [...$this->data, ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson('/api/v1/goals/'.goalOf($this->workspace)->id, $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'an empty name' => [['name' => ''], 'name'],
    'a name on two lines' => [['name' => "A\nB"], 'name'],
    'a long name' => [['name' => str_repeat('x', 151)], 'name'],
    'nothing to save' => [['target' => ['amount' => 0, 'currency' => 'EGP']], 'target'],
    'decimals' => [['target' => ['amount' => 1.5, 'currency' => 'EGP']], 'target'],
    'too much' => [['target' => ['amount' => 1000000000000000, 'currency' => 'EGP']], 'target.amount'],
    'a currency that is none' => [['target' => ['amount' => 5, 'currency' => 'XXX']], 'target.currency'],
    'a day that has passed' => [['target_on' => '2026-12-19'], 'target_on'],
    'a day that is none' => [['target_on' => '2026-13-01'], 'target_on'],
    'an account that is not there' => [['account_id' => '01j00000000000000000000000'], 'account_id'],
]);

it('keeps the day it has after that has passed', function () {
    $goal = goalOf($this->workspace, 1000, ['target_on' => '2026-12-20']);
    putAside($this->workspace, $goal, 1);
    Carbon::setTestNow('2027-02-20 10:00:00');
    ($this->client)()->patchJson("/api/v1/goals/{$goal->id}", ['name' => 'X', 'target_on' => '2026-12-20'])->assertOk()->assertJsonPath('data.months_left', 0)->assertJsonPath('data.suggested_monthly', money(999));
    ($this->client)()->patchJson("/api/v1/goals/{$goal->id}", ['target_on' => '2027-02-19'])->assertValidationFailed(['target_on']);
});

it('says what to put aside each month', function (string $today, string $on, int $saved, int $months, int $amount) {
    Carbon::setTestNow("{$today} 10:00:00");
    $goal = goalOf($this->workspace, 1000, ['target_on' => $on]);
    $saved === 0 ?: putAside($this->workspace, $goal, $saved);
    ($this->client)()->getJson("/api/v1/goals/{$goal->id}")->assertOk()->assertContract()->assertJsonPath('data.months_left', $months)->assertJsonPath('data.suggested_monthly', money($amount));
})->with([
    'this month' => ['2026-12-01', '2026-12-31', 0, 0, 1000],
    'from one day to the next' => ['2026-12-31', '2027-01-01', 0, 1, 500],
    'rounded up' => ['2026-12-31', '2027-02-01', 0, 2, 334],
    'some is there' => ['2026-12-31', '2027-02-01', 100, 2, 300],
    'all is there' => ['2026-12-31', '2027-02-01', 1200, 2, 0],
    'a leap day' => ['2028-02-29', '2029-02-28', 1, 12, 77],
]);

it('lists active goals first, the nearest day first, page by page', function () {
    $make = fn (string $name, ?string $on, bool $isArchived = false, int $saved = 0) => tap(goalOf($this->workspace, 100, ['name' => $name, 'target_on' => $on]), function ($goal) use ($isArchived, $saved) {
        $saved === 0 ?: putAside($this->workspace, $goal, $saved);
        ! $isArchived ?: ($this->client)()->patchJson("/api/v1/goals/{$goal->id}", ['is_archived' => true])->assertOk();
    });
    $make('Old', '2026-12-21', isArchived: true);
    $make('No day', null);
    $make('Late', '2030-01-01');
    $make('Done', '2026-12-22', saved: 100);
    $make('Soon', '2026-12-31');
    $names = [];
    $cursor = null;
    do {
        $page = ($this->client)()->getJson('/api/v1/goals?limit=2'.($cursor === null ? '' : "&cursor={$cursor}"))->assertOk()->assertContract();
        array_push($names, ...array_column($page->json('data'), 'name'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);
    expect($names)->toBe(['Soon', 'Late', 'No day', 'Done', 'Old']);
    $filtered = fn (string $status) => ($this->client)()->getJson("/api/v1/goals?filter[status]={$status}");
    expect(array_column($filtered('active,reached')->assertOk()->json('data'), 'name'))->toBe(['Soon', 'Late', 'No day', 'Done']);
    $filtered('lost')->assertValidationFailed(['filter.status'])->assertContract();

    foreach (range(1, 3) as $n) {
        $make("Later {$n}", '2031-01-01');
    }
    $widget = widgetFor($this, $this->workspace, $this->workspace->owner, 'goals');
    expect($widget['count'])->toBe(6)->and(array_slice(array_column($widget['goals'], 'name'), 0, 2))->toBe(['Soon', 'Late'])->and($widget['goals'])->toHaveCount(4);
});

it('follows a new target, and stays archived until it is brought back', function () {
    $goal = goalOf($this->workspace, 1000);
    putAside($this->workspace, $goal, 600);
    $patch = fn (array $data) => ($this->client)()->patchJson("/api/v1/goals/{$goal->id}", $data);
    $patch(['target' => money(600)])->assertOk()->assertJsonPath('data.status', 'reached')->assertJsonPath('data.percent', 100);
    expect($this->raised)->toBe(1);
    $patch(['target' => money(601)])->assertJsonPath('data.status', 'active')->assertJsonPath('data.percent', 99);
    $patch(['is_archived' => true])->assertOk()->assertContract()->assertJsonPath('data.status', 'archived')->assertJsonPath('data.can.contribute', false);
    $patch(['target' => money(300)])->assertJsonPath('data.status', 'archived')->assertJsonPath('data.percent', 200)->assertJsonPath('data.missing', money(0));
    $patch(['is_archived' => false])->assertJsonPath('data.status', 'reached');
    $patch(['is_archived' => false])->assertOk();
    // Only what somebody did since then reaches it.
    expect($this->raised)->toBe(1);
    $patch(['target' => money(600, 'USD')])->assertApiError(409, 'goal_has_contributions')->assertContract();
});

it('is kept only in a shared account, and hides one that is hidden later', function () {
    $member = Tenants::member($this->workspace);
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $unknown = ($this->client)($member)->postJson('/api/v1/goals', [...$this->data, 'account_id' => '01j00000000000000000000000'])->assertValidationFailed(['account_id'])->json('error');
    foreach ([$member, $this->workspace->owner] as $user) {
        expect(($this->client)($user)->postJson('/api/v1/goals', [...$this->data, 'account_id' => $mine->id])->assertValidationFailed(['account_id'])->json('error'))->toBe($unknown);
    }
    $archived = Accounts::make($this->workspace);
    ($this->client)()->postJson("/api/v1/accounts/{$archived->id}/archive")->assertOk();
    ($this->client)()->postJson('/api/v1/goals', [...$this->data, 'account_id' => $archived->id])->assertValidationFailed(['account_id']);

    $own = Accounts::make($this->workspace, ['name' => 'Box'], as: $member);
    $goal = goalOf($this->workspace, data: ['account_id' => $own->id], by: $member);
    ($this->client)()->deleteJson("/api/v1/accounts/{$own->id}")->assertApiError(409, 'account_in_use');
    Tenants::within($this->workspace, fn () => app(UpdateAccount::class)->handle($own, ['visibility' => 'private']), as: $member);
    foreach (["goals/{$goal->id}" => 'data.account', 'goals' => 'data.0.account', 'dashboard?keys=goals' => 'widgets.0.data.goals.0.account'] as $url => $path) {
        ($this->client)($member)->getJson("/api/v1/{$url}")->assertOk()->assertJsonPath($path, ['id' => $own->id, 'name' => 'Box']);
        ($this->client)()->getJson("/api/v1/{$url}")->assertOk()->assertContract()->assertJsonPath($path, null);
    }
});

it('lets members do what their role allows, and reach what they made', function () {
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $member = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Saver', ['goals.view', 'goals.create', 'goals.update', 'goals.delete']));
    $goal = goalOf($this->workspace);
    ($this->client)($viewer)->getJson("/api/v1/goals/{$goal->id}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false, 'contribute' => false]);
    ($this->client)($viewer)->postJson('/api/v1/goals', $this->data)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($member)->getJson("/api/v1/goals/{$goal->id}")->assertJsonPath('data.can', ['update' => false, 'delete' => false, 'contribute' => true]);
    foreach ([$viewer, $member] as $user) {
        ($this->client)($user)->patchJson("/api/v1/goals/{$goal->id}", ['name' => 'X'])->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($user)->deleteJson("/api/v1/goals/{$goal->id}")->assertApiError(403, 'forbidden')->assertContract();
    }
    $own = goalOf($this->workspace, by: $member);
    ($this->client)($member)->patchJson("/api/v1/goals/{$own->id}", ['name' => 'X'])->assertOk();
    ($this->client)()->deleteJson("/api/v1/goals/{$own->id}")->assertNoContent();
    $none = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nothing', ['accounts.view']));
    foreach (['goals', "goals/{$goal->id}", "goals/{$goal->id}/contributions"] as $url) {
        ($this->client)($none)->getJson("/api/v1/{$url}")->assertApiError(403, 'forbidden')->assertContract();
    }
});

it('is closed to other workspaces, and while it is switched off', function () {
    $goal = goalOf($this->workspace);
    $contribution = putAside($this->workspace, $goal, 5);
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'goals');
    $client = fn () => Tenants::as($this, $other->owner, $other);
    $client()->getJson('/api/v1/goals')->assertOk()->assertJsonCount(0, 'data');
    foreach ([['get', ''], ['patch', ''], ['delete', ''], ['get', '/contributions'], ['delete', "/contributions/{$contribution->id}"]] as [$method, $path]) {
        $client()->json($method, "/api/v1/goals/{$goal->id}{$path}")->assertApiError(404, 'not_found');
    }
    $client()->withHeader('Idempotency-Key', 'k1')->postJson("/api/v1/goals/{$goal->id}/contributions", ['amount' => money(5)])->assertApiError(404, 'not_found');
    $client()->postJson('/api/v1/goals', [...$this->data, 'account_id' => $this->account->id])->assertValidationFailed(['account_id']);
    expect(goalState($this->workspace, $goal))->toBe(['active', 5]);

    Features::disable($this->workspace, 'goals');
    ($this->client)()->getJson('/api/v1/goals')->assertApiError(403, 'module_disabled')->assertContract();
});
