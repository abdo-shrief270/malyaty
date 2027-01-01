<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Departments\Models\Department;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2027-01-12 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'departments');
    $this->account = Accounts::make($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
});

it('makes, lists, changes, archives and deletes a department', function () {
    $created = ($this->client)()->postJson('/api/v1/departments', ['name' => 'Sales'])->assertCreated()->assertContract();
    $sales = $created->json('data.id');
    expect($created->json('data'))->toBe([
        'id' => $sales, 'parent_id' => null, 'name' => 'Sales', 'is_archived' => false, 'can' => ['update' => true, 'archive' => true, 'delete' => true], 'created_at' => '2027-01-12T10:00:00Z',
    ]);
    $office = companyDepartment($this->workspace, 'Office')->id;
    $marketing = ($this->client)()->postJson('/api/v1/departments', ['name' => 'Marketing', 'parent_id' => strtoupper($sales)])->assertCreated()->assertContract()->assertJsonPath('data.parent_id', $sales)->json('data.id');
    $names = fn (string $query = '') => ($this->client)()->getJson("/api/v1/departments?{$query}")->assertOk()->assertContract()->json('data.*.name');
    // Each is followed by its parts.
    expect($names())->toBe(['Sales', 'Marketing', 'Office']);

    // The parts go with it, and come back one by one.
    ($this->client)()->patchJson("/api/v1/departments/{$sales}", ['is_archived' => true])->assertOk()->assertContract();
    expect($names('filter[is_archived]=0'))->toBe(['Office'])
        ->and(logOf($this->workspace, $sales)->last()->changes['children_archived'])->toBe([$marketing]);
    ($this->client)()->patchJson("/api/v1/departments/{$marketing}", ['is_archived' => false])->assertApiError(409, 'department_parent_archived')->assertContract();
    ($this->client)()->patchJson("/api/v1/departments/{$sales}", ['is_archived' => false])->assertOk();
    expect($names('filter[is_archived]=true'))->toBe(['Marketing']);
    ($this->client)()->patchJson("/api/v1/departments/{$marketing}", ['is_archived' => false, 'name' => 'Ads'])->assertOk();

    ($this->client)()->deleteJson("/api/v1/departments/{$sales}")->assertApiError(409, 'department_has_children')->assertContract();
    ($this->client)()->patchJson("/api/v1/departments/{$marketing}", ['parent_id' => $office])->assertOk();
    expect($names())->toBe(['Sales', 'Office', 'Ads']);
    ($this->client)()->deleteJson("/api/v1/departments/{$sales}")->assertNoContent()->assertContract();
    ($this->client)()->patchJson("/api/v1/departments/{$sales}", ['name' => 'X'])->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->deleteJson("/api/v1/departments/{$sales}")->assertApiError(404, 'not_found')->assertContract();
});

it('goes two levels deep and no deeper', function () {
    [$sales, $office, $closed] = [companyDepartment($this->workspace), companyDepartment($this->workspace, 'Office'), companyDepartment($this->workspace, 'Closed')];
    $marketing = companyDepartment($this->workspace, 'Marketing', $sales);
    ($this->client)()->patchJson("/api/v1/departments/{$closed->id}", ['is_archived' => true])->assertOk();
    foreach ([[$sales->id, $office->id], [$office->id, $office->id], [$office->id, $marketing->id], [$office->id, $closed->id], [$office->id, '01jabcdefghjkmnpqrstvwxyz1']] as [$id, $parent]) {
        ($this->client)()->patchJson("/api/v1/departments/{$id}", ['parent_id' => $parent])->assertValidationFailed(['parent_id'])->assertContract();
    }
    ($this->client)()->postJson('/api/v1/departments', ['name' => 'X', 'parent_id' => $marketing->id])->assertValidationFailed(['parent_id']);
    ($this->client)()->patchJson("/api/v1/departments/{$marketing->id}", ['parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null);
    ($this->client)()->patchJson("/api/v1/departments/{$sales->id}", ['parent_id' => $office->id])->assertOk();
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/departments', ['name' => 'X', ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson('/api/v1/departments/'.companyDepartment($this->workspace)->id, $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'no name' => [['name' => ''], 'name'],
    'a name on two lines' => [['name' => "A\nB"], 'name'],
    'a long name' => [['name' => str_repeat('x', 151)], 'name'],
    'a parent that is no id' => [['parent_id' => 'x'], 'parent_id'],
]);

it('has an end', function () {
    Tenants::within($this->workspace, fn () => DB::table('departments')->insert(array_map(fn (int $number) => [
        'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->workspace->id, 'name' => "D{$number}", 'created_at' => now(), 'updated_at' => now(),
    ], range(1, Department::MAX_PER_WORKSPACE))));
    ($this->client)()->postJson('/api/v1/departments', ['name' => 'X'])->assertApiError(409, 'department_limit_reached')->assertContract();
});

it('follows the rights of the role', function () {
    $path = '/api/v1/departments/'.companyDepartment($this->workspace)->id;
    $calls = [['postJson', '/api/v1/departments', ['name' => 'X']], ['patchJson', $path, ['name' => 'X']], ['deleteJson', $path, []]];
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->client)($viewer)->getJson('/api/v1/departments')->assertOk()->assertContract()->assertJsonPath('data.0.can', ['update' => false, 'archive' => false, 'delete' => false]);
    ($this->client)($viewer)->getJson('/api/v1/departments/summary')->assertOk()->assertContract();
    foreach ($calls as [$method, $url, $body]) {
        ($this->client)($viewer)->{$method}($url, $body)->assertApiError(403, 'forbidden')->assertContract();
    }

    $member = Tenants::member($this->workspace);
    foreach (array_slice($calls, 1) as [$method, $url, $body]) {
        ($this->client)($member)->{$method}($url, $body)->assertApiError(403, 'forbidden');
    }
    $mine = ($this->client)($member)->postJson('/api/v1/departments', ['name' => 'Mine'])->assertCreated()->json('data.id');
    ($this->client)($member)->patchJson("/api/v1/departments/{$mine}", ['name' => 'Ours'])->assertOk();
    ($this->client)($member)->deleteJson("/api/v1/departments/{$mine}")->assertNoContent();

    $helper = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Helper', ['departments.view']));
    ($this->client)($helper)->getJson('/api/v1/departments')->assertOk();
    ($this->client)($helper)->getJson('/api/v1/departments/summary')->assertApiError(403, 'forbidden')->assertContract();
    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nobody', ['transactions.view']));
    ($this->client)($nobody)->getJson('/api/v1/departments')->assertApiError(403, 'forbidden')->assertContract();
});

it('archives one with its parts only for who may change each of them', function () {
    $member = Tenants::member($this->workspace);
    $mine = companyDepartment($this->workspace, 'Mine', by: $member);
    $part = companyDepartment($this->workspace, 'Theirs', $mine);
    companyDepartment($this->workspace, 'Also mine', $mine, $member);
    $can = fn () => ($this->client)($member)->getJson('/api/v1/departments')->assertOk()->assertContract()->json('data.0.can');
    $archive = fn () => ($this->client)($member)->patchJson("/api/v1/departments/{$mine->id}", ['name' => 'Gone', 'is_archived' => true]);

    expect($can())->toBe(['update' => true, 'archive' => false, 'delete' => true])
        ->and(($this->client)($member)->getJson('/api/v1/departments/summary')->assertContract()->json('data.departments.0.department.can.archive'))->toBeFalse();
    $archive()->assertApiError(403, 'forbidden')->assertContract();
    expect([$mine->refresh()->only(['name', 'is_archived']), $part->refresh()->is_archived])->toBe([['name' => 'Mine', 'is_archived' => false], false]);
    // Everything else of it is the member's, and so is archiving it once that part is away.
    ($this->client)($member)->patchJson("/api/v1/departments/{$mine->id}", ['name' => 'Ours'])->assertOk()->assertJsonPath('data.can.archive', false);
    ($this->client)()->patchJson("/api/v1/departments/{$part->id}", ['is_archived' => true])->assertOk();
    expect($can()['archive'])->toBeTrue();
    $archive()->assertOk();
});

it('reads the list and the sums with as many queries for one department as for many', function () {
    $count = function (string $url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->client)()->getJson($url)->assertOk();

        return count(DB::getQueryLog());
    };
    $urls = ['/api/v1/departments', '/api/v1/departments/summary'];
    companyDepartment($this->workspace);
    array_map($count, $urls);
    $one = array_map($count, $urls);
    foreach (range(1, 5) as $number) {
        companyDepartment($this->workspace, "D{$number}");
    }
    expect(array_map($count, $urls))->toBe($one);
});

it('keeps everything inside the workspace, and is for companies only', function () {
    $department = companyDepartment($this->workspace);
    $path = "/api/v1/departments/{$department->id}";
    $other = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP']);
    Features::enable($other, 'departments');
    $theirs = Tenants::as($this, $other->owner, $other);
    $theirs->getJson('/api/v1/departments')->assertOk()->assertJsonPath('data', []);
    $theirs->getJson('/api/v1/departments/summary')->assertOk()->assertJsonPath('data.departments', []);
    $theirs->patchJson($path, ['name' => 'X'])->assertApiError(404, 'not_found');
    $theirs->deleteJson($path)->assertApiError(404, 'not_found');
    $theirs->postJson('/api/v1/departments', ['name' => 'X', 'parent_id' => $department->id])->assertValidationFailed(['parent_id']);
    $theirs->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => Accounts::make($other)->id, 'amount' => money(1), 'lines' => [['department_id' => $department->id]]])->assertValidationFailed(['lines.0.department_id']);

    Features::disable($this->workspace, 'departments');
    ($this->client)()->getJson('/api/v1/departments')->assertApiError(403, 'module_disabled')->assertContract();
    $personal = Tenants::workspace();
    Tenants::as($this, $personal->owner, $personal)->getJson('/api/v1/departments')->assertStatus(403);
});

it('takes a department for a line while the module is on, and finds its transactions', function () {
    $department = companyDepartment($this->workspace);
    $body = fn (string $id) => ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(1), 'lines' => [['department_id' => $id]]];
    $id = ($this->client)()->postJson('/api/v1/transactions', $body(strtoupper($department->id)))->assertCreated()->assertContract()->assertJsonPath('data.lines.0.department_id', $department->id)->json('data.id');
    ($this->client)()->postJson('/api/v1/transactions', $body('01jabcdefghjkmnpqrstvwxyz1'))->assertValidationFailed(['lines.0.department_id'])->assertContract();
    Transactions::expense($this->workspace, $this->account);
    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $private = Transactions::expense($this->workspace, $hidden, data: ['lines' => [['department_id' => $department->id]]], as: $member)->id;
    $found = fn ($user) => ($this->client)($user)->getJson('/api/v1/transactions?filter[department_id]='.strtoupper($department->id))->assertOk()->assertContract()->json('data.*.id');
    expect($found(null))->toBe([$id])->and($found($member))->toBe([$private, $id]);
    ($this->client)()->getJson('/api/v1/transactions?filter[department_id]=x')->assertValidationFailed(['filter.department_id'])->assertContract();

    // Nothing new on an archived one, and what it has it keeps, also without the module.
    ($this->client)()->patchJson("/api/v1/departments/{$department->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->postJson('/api/v1/transactions', $body($department->id))->assertValidationFailed(['lines.0.department_id']);
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(3)])->assertOk()->assertJsonPath('data.lines.0.department_id', $department->id);
    Features::disable($this->workspace, 'departments');
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(5)])->assertOk()->assertJsonPath('data.lines.0.department_id', $department->id);
    ($this->client)()->postJson('/api/v1/transactions', $body($department->id))->assertValidationFailed(['lines.0.department_id']);
});

it('says no more than that something uses it, also something private', function () {
    $department = companyDepartment($this->workspace);
    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private', 'name' => 'Secret box'], as: $member);
    Transactions::expense($this->workspace, $hidden, 777700, ['description' => 'Secret gift', 'lines' => [['department_id' => $department->id]]], as: $member);
    $answer = ($this->client)()->deleteJson("/api/v1/departments/{$department->id}")->assertApiError(409, 'department_in_use')->assertContract();
    $summary = fn ($user) => ($this->client)($user)->getJson('/api/v1/departments/summary')->assertOk()->json('data.total.amount');
    expect([$summary(null), $summary($member)])->toBe([0, 777700]);
    $seen = json_encode([$answer->json(), ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json()]);
    expect($seen)->not->toContain($hidden->id)->not->toContain('Secret')->not->toContain('7777')->toContain('department.created');
});

it('is in the capabilities only while it is on', function () {
    $read = fn () => ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertContract()->json();
    $on = $read();
    expect(collect($on['nav'])->firstWhere('key', 'departments'))->toMatchArray(['route' => '/app/departments', 'icon' => 'network'])->and($on['fields']['transaction.department'])->toBeTrue();
    Features::disable($this->workspace, 'departments');
    $off = $read();
    expect(json_encode($off['nav']))->not->toContain('departments')->and($off['fields']['transaction.department'])->toBeFalse();
});
