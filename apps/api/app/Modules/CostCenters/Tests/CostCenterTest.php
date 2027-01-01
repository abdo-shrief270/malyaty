<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2027-01-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'cost_centers');
    $this->account = Accounts::make($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
});

it('makes, shows, lists, changes, archives and deletes a cost center', function () {
    $created = ($this->client)()->postJson('/api/v1/cost-centers', ['type' => 'vehicle', 'name' => 'Nissan Sunny', 'plate' => 'ABC 123', 'model' => '2019'])->assertCreated()->assertContract();
    $id = $created->json('data.id');
    expect($created->json('data'))->toBe([
        'id' => $id, 'type' => 'vehicle', 'name' => 'Nissan Sunny', 'plate' => 'ABC 123', 'model' => '2019', 'odometer' => null, 'is_archived' => false,
        'can' => ['update' => true, 'delete' => true], 'created_at' => '2027-01-12T10:00:00Z',
    ]);
    ($this->client)()->getJson("/api/v1/cost-centers/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));
    $home = carOf($this->workspace, ['type' => 'property', 'name' => 'Flat'])->id;
    $ids = fn (string $query) => ($this->client)()->getJson("/api/v1/cost-centers?{$query}")->assertOk()->assertContract()->json('data.*.id');
    expect($ids(''))->toBe([$home, $id])->and($ids('filter[type]=vehicle'))->toBe([$id])->and($ids('limit=1'))->toBe([$home]);
    ($this->client)()->getJson('/api/v1/cost-centers?filter[type]=boat')->assertValidationFailed(['filter.type'])->assertContract();

    ($this->client)()->patchJson("/api/v1/cost-centers/{$id}", ['plate' => null, 'is_archived' => true])->assertOk()->assertContract()->assertJsonPath('data.plate', null)->assertJsonPath('data.is_archived', true);
    ($this->client)()->patchJson("/api/v1/cost-centers/{$id}", ['is_archived' => true])->assertOk();
    expect($ids('filter[is_archived]=false'))->toBe([$home])->and($ids('filter[is_archived]=1'))->toBe([$id])
        ->and(logOf($this->workspace, $id)->pluck('action')->all())->toBe(['cost_center.created', 'cost_center.updated']);

    ($this->client)()->deleteJson("/api/v1/cost-centers/{$id}")->assertNoContent()->assertContract();
    foreach (['getJson', 'patchJson', 'deleteJson'] as $method) {
        ($this->client)()->{$method}("/api/v1/cost-centers/{$id}")->assertApiError(404, 'not_found')->assertContract();
    }
    foreach (['summary', 'logs', 'reminders'] as $part) {
        ($this->client)()->getJson("/api/v1/cost-centers/{$id}/{$part}")->assertApiError(404, 'not_found')->assertContract();
    }
});

it('pages a list that has odometers', function () {
    $cars = array_map(fn (int $number) => carOf($this->workspace, ['name' => "Car {$number}"]), range(1, 3));
    fuelLogOf($this->workspace, $cars[1], ['odometer' => 500, 'logged_on' => '2027-01-02']);
    fuelLogOf($this->workspace, $cars[1], ['odometer' => 90, 'logged_on' => '2027-01-01']);
    $first = ($this->client)()->getJson('/api/v1/cost-centers?limit=2')->assertOk()->assertContract();
    $second = ($this->client)()->getJson('/api/v1/cost-centers?limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk()->assertContract();
    expect([...$first->json('data.*.name'), ...$second->json('data.*.name')])->toBe(['Car 3', 'Car 2', 'Car 1'])
        ->and($first->json('data.*.odometer'))->toBe([null, ['value' => 500, 'logged_on' => '2027-01-02']]);
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/cost-centers', ['type' => 'vehicle', 'name' => 'X', ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson('/api/v1/cost-centers/'.carOf($this->workspace)->id, $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'no name' => [['name' => ''], 'name'],
    'a name on two lines' => [['name' => "A\nB"], 'name'],
    'a long name' => [['name' => str_repeat('x', 151)], 'name'],
    'another type' => [['type' => 'boat'], 'type'],
    'a long plate' => [['plate' => str_repeat('1', 31)], 'plate'],
    'a model that is no text' => [['model' => 2019], 'model'],
]);

it('does not make one that is archived already', function () {
    ($this->client)()->postJson('/api/v1/cost-centers', ['type' => 'vehicle', 'name' => 'X', 'is_archived' => false])->assertValidationFailed(['is_archived']);
    ($this->client)()->postJson('/api/v1/cost-centers', [])->assertValidationFailed(['name', 'type'])->assertContract();
});

it('follows the rights of the role', function () {
    $car = carOf($this->workspace);
    $path = "/api/v1/cost-centers/{$car->id}";
    $log = fuelLogOf($this->workspace, $car)->id;
    $reminder = reminderOf($this->workspace, $car)->id;
    $calls = [
        ['postJson', '/api/v1/cost-centers', ['type' => 'vehicle', 'name' => 'X']], ['patchJson', $path, ['name' => 'X']], ['deleteJson', $path, []],
        ['postJson', "{$path}/logs", ['odometer' => 5]], ['patchJson', "{$path}/logs/{$log}", ['note' => 'X']], ['deleteJson', "{$path}/logs/{$log}", []],
        ['postJson', "{$path}/reminders", ['title' => 'X', 'due_odometer' => 5]], ['patchJson', "{$path}/reminders/{$reminder}", ['title' => 'X']], ['deleteJson', "{$path}/reminders/{$reminder}", []],
        ['postJson', "{$path}/reminders/{$reminder}/done", []], ['postJson', "{$path}/reminders/{$reminder}/snooze", ['until' => '2028-01-01']],
    ];
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    foreach (['', '/summary', '/logs', '/reminders'] as $part) {
        ($this->client)($viewer)->getJson($path.$part)->assertOk()->assertContract();
    }
    ($this->client)($viewer)->getJson($path)->assertJsonPath('data.can', ['update' => false, 'delete' => false]);
    ($this->client)($viewer)->getJson("{$path}/logs")->assertJsonPath('data.0.can', ['update' => false, 'delete' => false, 'cancel_transaction' => false]);
    ($this->client)($viewer)->getJson("{$path}/reminders")->assertJsonPath('data.0.can', ['update' => false, 'delete' => false, 'complete' => false]);
    foreach ($calls as [$method, $url, $body]) {
        ($this->client)($viewer)->{$method}($url, $body)->assertApiError(403, 'forbidden')->assertContract();
    }

    // A member shares the car, and changes what they wrote themselves.
    $member = Tenants::member($this->workspace);
    foreach (array_slice($calls, 1, 2) as [$method, $url, $body]) {
        ($this->client)($member)->{$method}($url, $body)->assertApiError(403, 'forbidden');
    }
    ($this->client)($member)->patchJson("{$path}/logs/{$log}", ['note' => 'X'])->assertApiError(403, 'forbidden');
    ($this->client)($member)->patchJson("{$path}/reminders/{$reminder}", ['title' => 'X'])->assertApiError(403, 'forbidden');
    ($this->client)($member)->postJson("{$path}/reminders/{$reminder}/snooze", ['until' => '2028-01-01'])->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false, 'complete' => true]);
    ($this->client)($member)->postJson("{$path}/reminders/{$reminder}/done")->assertOk();
    $mine = ($this->client)($member)->postJson("{$path}/logs", ['odometer' => 5])->assertCreated()->json('data.id');
    ($this->client)($member)->patchJson("{$path}/logs/{$mine}", ['odometer' => 6])->assertOk();
    ($this->client)($member)->deleteJson("{$path}/logs/{$mine}")->assertNoContent();

    // Without sight of money, and without the right to record it.
    $helper = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Driver', ['cost_centers.view', 'cost_centers.create', 'accounts.view']));
    $paid = fuelLogOf($this->workspace, $car, ['amount' => Money::of(5, 'EGP'), 'account_id' => $this->account->id])->transaction_id;
    ($this->client)($helper)->getJson("{$path}/logs")->assertOk()->assertJsonPath('data.0.expense', null);
    ($this->client)($helper)->getJson("{$path}/summary")->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($helper)->postJson("{$path}/logs", ['fuel_liters' => '5'])->assertCreated();
    ($this->client)($helper)->postJson("{$path}/logs", ['fuel_liters' => '5', 'amount' => money(5), 'account_id' => $this->account->id])->assertApiError(403, 'forbidden');
    ($this->client)($helper)->postJson("{$path}/logs", ['fuel_liters' => '5', 'transaction_id' => $paid])->assertApiError(403, 'forbidden');
});

it('keeps everything inside the workspace', function () {
    $car = carOf($this->workspace);
    $path = "/api/v1/cost-centers/{$car->id}";
    $log = fuelLogOf($this->workspace, $car)->id;
    $reminder = reminderOf($this->workspace, $car)->id;
    $other = Tenants::workspace();
    Features::enable($other, 'cost_centers');
    $theirs = Tenants::as($this, $other->owner, $other);
    $theirs->getJson('/api/v1/cost-centers')->assertOk()->assertJsonPath('data', []);
    foreach ([
        ['getJson', $path, []], ['patchJson', $path, ['name' => 'X']], ['deleteJson', $path, []], ['getJson', "{$path}/summary", []], ['getJson', "{$path}/logs", []],
        ['postJson', "{$path}/logs", ['odometer' => 5]], ['patchJson', "{$path}/logs/{$log}", ['note' => 'X']], ['deleteJson', "{$path}/logs/{$log}", []], ['getJson', "{$path}/reminders", []],
        ['postJson', "{$path}/reminders", ['title' => 'X', 'due_odometer' => 5]], ['patchJson', "{$path}/reminders/{$reminder}", ['title' => 'X']], ['deleteJson', "{$path}/reminders/{$reminder}", []],
        ['postJson', "{$path}/reminders/{$reminder}/done", []], ['postJson', "{$path}/reminders/{$reminder}/snooze", ['until' => '2028-01-01']],
    ] as [$method, $url, $body]) {
        $theirs->{$method}($url, $body)->assertApiError(404, 'not_found');
    }
    // Nor through a car of their own, or a transaction.
    $own = carOf($other)->id;
    $theirs->patchJson("/api/v1/cost-centers/{$own}/logs/{$log}", ['note' => 'X'])->assertApiError(404, 'not_found');
    $theirs->postJson("/api/v1/cost-centers/{$own}/reminders/{$reminder}/done")->assertApiError(404, 'not_found');
    $theirs->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => Accounts::make($other)->id, 'amount' => money(1), 'lines' => [['cost_center_id' => $car->id]]])->assertValidationFailed(['lines.0.cost_center_id']);
    $foreign = Transactions::expense($this->workspace, $this->account)->id;
    $theirs->postJson("/api/v1/cost-centers/{$own}/logs", ['fuel_liters' => '5', 'transaction_id' => $foreign])->assertValidationFailed(['transaction_id']);

    Features::disable($this->workspace, 'cost_centers');
    ($this->client)()->getJson($path)->assertApiError(403, 'module_disabled')->assertContract();
});

it('takes a cost center for a line while the module is on, and finds its transactions', function () {
    $car = carOf($this->workspace);
    $body = fn (string $id) => ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(1), 'lines' => [['cost_center_id' => $id]]];
    $id = ($this->client)()->postJson('/api/v1/transactions', $body(strtoupper($car->id)))->assertCreated()->assertContract()->assertJsonPath('data.lines.0.cost_center_id', $car->id)->json('data.id');
    ($this->client)()->postJson('/api/v1/transactions', $body('01jabcdefghjkmnpqrstvwxyz1'))->assertValidationFailed(['lines.0.cost_center_id'])->assertContract();
    Transactions::expense($this->workspace, $this->account);
    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $private = Transactions::expense($this->workspace, $hidden, data: ['lines' => [['cost_center_id' => $car->id]]], as: $member)->id;
    $found = fn ($user) => ($this->client)($user)->getJson('/api/v1/transactions?filter[cost_center_id]='.strtoupper($car->id))->assertOk()->assertContract()->json('data.*.id');
    expect($found(null))->toBe([$id])->and($found($member))->toBe([$private, $id]);
    ($this->client)()->getJson('/api/v1/transactions?filter[cost_center_id]=x')->assertValidationFailed(['filter.cost_center_id'])->assertContract();

    // Nothing new on an archived one, and what it has it keeps, also without the module.
    ($this->client)()->patchJson("/api/v1/cost-centers/{$car->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->postJson('/api/v1/transactions', $body($car->id))->assertValidationFailed(['lines.0.cost_center_id']);
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(3)])->assertOk()->assertJsonPath('data.lines.0.cost_center_id', $car->id);
    Features::disable($this->workspace, 'cost_centers');
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(5)])->assertOk()->assertJsonPath('data.lines.0.cost_center_id', $car->id);
    ($this->client)()->postJson('/api/v1/transactions', $body($car->id))->assertValidationFailed(['lines.0.cost_center_id']);
});

it('deletes none that something points at, also something private', function (Closure $use) {
    Features::enable($this->workspace, 'budgets');
    $car = carOf($this->workspace);
    $use->call($this, $car);
    ($this->client)()->deleteJson("/api/v1/cost-centers/{$car->id}")->assertApiError(409, 'cost_center_in_use')->assertContract();
})->with([
    'a log' => [fn ($car) => fuelLogOf($this->workspace, $car)],
    'a reminder' => [fn ($car) => reminderOf($this->workspace, $car)],
    'a budget' => [fn ($car) => ($this->client)()->postJson('/api/v1/budgets', ['scope_type' => 'cost_center', 'scope_id' => $car->id, 'amount' => money(500)])->assertCreated()],
    'a private expense' => [function ($car) {
        $member = Tenants::member($this->workspace);
        Transactions::expense($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member), data: ['lines' => [['cost_center_id' => $car->id]]], as: $member);
    }],
]);

it('is in the capabilities only while it is on', function () {
    $read = fn () => ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertContract()->json('data');
    $on = $read();
    $nav = collect($on['nav'])->firstWhere('key', 'cost_centers');
    expect($nav)->toMatchArray(['route' => '/app/assets', 'icon' => 'car'])->and(json_encode($on['fields']))->toContain('cost_center')->and(json_encode($on))->toContain('asset_reminders')->toContain('asset_log.create');
    Features::disable($this->workspace, 'cost_centers');
    expect(json_encode($read()))->not->toContain('asset_reminders')->not->toContain('asset_log.create')->not->toContain('\/app\/assets')->not->toContain('transaction.cost_center');
});

it('leaves nothing behind when it fails on the way', function () {
    $car = carOf($this->workspace);
    // The expense is there already when the odometer turns out to be wrong.
    fuelLogOf($this->workspace, $car, ['odometer' => 1000, 'logged_on' => '2027-01-10']);
    $before = [balanceOf($this->account), DB::table('transactions')->count(), DB::table('activity_log')->count(), DB::table('asset_logs')->count()];
    ($this->client)()->postJson("/api/v1/cost-centers/{$car->id}/logs", ['fuel_liters' => '40', 'odometer' => 999, 'amount' => money(60000), 'account_id' => $this->account->id])->assertValidationFailed(['odometer']);
    expect([balanceOf($this->account), DB::table('transactions')->count(), DB::table('activity_log')->count(), DB::table('asset_logs')->count()])->toBe($before);
});
