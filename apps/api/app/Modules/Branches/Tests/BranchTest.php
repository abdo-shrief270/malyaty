<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Branches\Models\Branch;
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
    Features::enable($this->workspace, 'branches');
    $this->account = Accounts::make($this->workspace, ['name' => 'Till']);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
});

it('makes, lists, changes, archives and deletes a branch', function () {
    $created = ($this->client)()->postJson('/api/v1/branches', ['name' => 'Downtown', 'code' => 'DT'])->assertCreated()->assertContract();
    $id = $created->json('data.id');
    expect($created->json('data'))->toBe([
        'id' => $id, 'name' => 'Downtown', 'code' => 'DT', 'is_archived' => false, 'accounts' => [], 'can' => ['update' => true, 'delete' => true], 'created_at' => '2027-01-12T10:00:00Z',
    ]);
    $other = companyBranch($this->workspace, 'Nasr City')->id;
    $ids = fn (string $query = '') => ($this->client)()->getJson("/api/v1/branches?{$query}")->assertOk()->assertContract()->json('data.*.id');
    expect($ids())->toBe([$id, $other]);

    ($this->client)()->patchJson("/api/v1/branches/{$id}", ['code' => null, 'is_archived' => true])->assertOk()->assertContract()->assertJsonPath('data.code', null)->assertJsonPath('data.is_archived', true);
    ($this->client)()->patchJson("/api/v1/branches/{$id}", ['is_archived' => true])->assertOk();
    expect($ids('filter[is_archived]=false'))->toBe([$other])->and($ids('filter[is_archived]=1'))->toBe([$id])
        ->and(logOf($this->workspace, $id)->pluck('action')->all())->toBe(['branch.created', 'branch.updated']);
    ($this->client)()->getJson('/api/v1/branches?filter[is_archived]=x')->assertValidationFailed(['filter.is_archived'])->assertContract();

    ($this->client)()->deleteJson("/api/v1/branches/{$id}")->assertNoContent()->assertContract();
    ($this->client)()->patchJson("/api/v1/branches/{$id}", ['name' => 'X'])->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->deleteJson("/api/v1/branches/{$id}")->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->putJson("/api/v1/branches/{$id}/accounts", ['account_ids' => []])->assertApiError(404, 'not_found')->assertContract();
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson('/api/v1/branches', ['name' => 'X', ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson('/api/v1/branches/'.companyBranch($this->workspace)->id, $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'no name' => [['name' => ''], 'name'],
    'a name on two lines' => [['name' => "A\nB"], 'name'],
    'a long name' => [['name' => str_repeat('x', 151)], 'name'],
    'a long code' => [['code' => str_repeat('1', 21)], 'code'],
]);

it('gives a code to one branch only, and takes it back from a deleted one', function () {
    $first = companyBranch($this->workspace, 'A', ['code' => 'DT']);
    $second = companyBranch($this->workspace, 'B', ['code' => 'NC']);
    ($this->client)()->postJson('/api/v1/branches', ['name' => 'C', 'code' => 'DT'])->assertValidationFailed(['code'])->assertContract();
    ($this->client)()->patchJson("/api/v1/branches/{$second->id}", ['code' => 'DT'])->assertValidationFailed(['code'])->assertContract();
    ($this->client)()->deleteJson("/api/v1/branches/{$first->id}")->assertNoContent();
    ($this->client)()->patchJson("/api/v1/branches/{$second->id}", ['code' => 'DT'])->assertOk();
});

it('has an end', function () {
    Tenants::within($this->workspace, fn () => DB::table('branches')->insert(array_map(fn (int $number) => [
        'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->workspace->id, 'name' => "B{$number}", 'created_at' => now(), 'updated_at' => now(),
    ], range(1, Branch::MAX_PER_WORKSPACE))));
    ($this->client)()->postJson('/api/v1/branches', ['name' => 'X'])->assertApiError(409, 'branch_limit_reached')->assertContract();
});

it('says which accounts belong to it', function () {
    [$downtown, $nasr] = [companyBranch($this->workspace), companyBranch($this->workspace, 'Nasr City')];
    $bank = Accounts::make($this->workspace, ['name' => 'Nile Bank']);
    $put = fn (string $id, array $accounts) => ($this->client)()->putJson("/api/v1/branches/{$id}/accounts", ['account_ids' => $accounts]);

    $put($downtown->id, [strtoupper($this->account->id), $bank->id])->assertOk()->assertContract()->assertJsonPath('data.accounts.*.name', ['Till', 'Nile Bank']);
    // An account has one branch: it leaves the old one. What was recorded stays there.
    $entry = Transactions::expense($this->workspace, $bank, data: ['branch_id' => $downtown->id]);
    $put($nasr->id, [$bank->id])->assertOk();
    expect(($this->client)()->getJson('/api/v1/branches')->assertContract()->json('data.*.accounts.*.name'))->toBe(['Till', 'Nile Bank'])
        ->and(stored($this->workspace, $entry)->branch_id)->toBe($downtown->id)
        ->and(logOf($this->workspace, $bank->id)->pluck('action')->all())->toBe(['account.created', 'account.branch_changed', 'account.branch_changed']);
    $put($nasr->id, [])->assertOk()->assertJsonPath('data.accounts', []);

    $put($nasr->id, [$bank->id, '01jabcdefghjkmnpqrstvwxyz1'])->assertValidationFailed(['account_ids.1'])->assertContract();
    ($this->client)()->putJson("/api/v1/branches/{$nasr->id}/accounts", [])->assertValidationFailed(['account_ids'])->assertContract();
    ($this->client)()->patchJson("/api/v1/branches/{$nasr->id}", ['is_archived' => true])->assertOk();
    $put($nasr->id, [$bank->id])->assertApiError(409, 'branch_is_archived')->assertContract();
    ($this->client)()->patchJson("/api/v1/branches/{$downtown->id}", ['is_archived' => true])->assertOk();
    $put($downtown->id, [$this->account->id])->assertOk();
    ($this->client)()->deleteJson("/api/v1/branches/{$downtown->id}")->assertApiError(409, 'branch_in_use');
});

it('follows the rights of the role', function () {
    $branch = companyBranch($this->workspace);
    $path = "/api/v1/branches/{$branch->id}";
    $calls = [
        ['postJson', '/api/v1/branches', ['name' => 'X']], ['patchJson', $path, ['name' => 'X']], ['putJson', "{$path}/accounts", ['account_ids' => []]], ['deleteJson', $path, []],
    ];
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    ($this->client)($viewer)->getJson('/api/v1/branches')->assertOk()->assertContract()->assertJsonPath('data.0.can', ['update' => false, 'delete' => false]);
    ($this->client)($viewer)->getJson('/api/v1/branches/summary')->assertOk()->assertContract();
    foreach ($calls as [$method, $url, $body]) {
        ($this->client)($viewer)->{$method}($url, $body)->assertApiError(403, 'forbidden')->assertContract();
    }

    // A member changes what they made, and gives it the accounts they may change.
    $member = Tenants::member($this->workspace);
    foreach (array_slice($calls, 1) as [$method, $url, $body]) {
        ($this->client)($member)->{$method}($url, $body)->assertApiError(403, 'forbidden');
    }
    $mine = ($this->client)($member)->postJson('/api/v1/branches', ['name' => 'Mine'])->assertCreated()->json('data.id');
    ($this->client)($member)->putJson("/api/v1/branches/{$mine}/accounts", ['account_ids' => [$this->account->id]])->assertApiError(403, 'forbidden')->assertContract();
    expect($this->account->refresh()->branch_id)->toBeNull();
    $own = Accounts::make($this->workspace, as: $member);
    ($this->client)($member)->putJson("/api/v1/branches/{$mine}/accounts", ['account_ids' => [$own->id]])->assertOk()->assertJsonPath('data.accounts.0.id', $own->id);

    $helper = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Helper', ['branches.view']));
    ($this->client)($helper)->getJson('/api/v1/branches')->assertOk()->assertJsonPath('data.1.accounts', []);
    ($this->client)($helper)->getJson('/api/v1/branches/summary')->assertApiError(403, 'forbidden')->assertContract();
    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nobody', ['accounts.view', 'transactions.view']));
    ($this->client)($nobody)->getJson('/api/v1/branches')->assertApiError(403, 'forbidden')->assertContract();
});

it('lets a member take their account out of a branch of somebody else into their own', function () {
    $branch = companyBranch($this->workspace);
    $member = Tenants::member($this->workspace);
    $own = Accounts::make($this->workspace, as: $member);
    ($this->client)()->putJson("/api/v1/branches/{$branch->id}/accounts", ['account_ids' => [$this->account->id, $own->id]])->assertOk();
    $mine = companyBranch($this->workspace, 'Mine', by: $member);
    // The right to change the account is enough: it is the account that moves.
    ($this->client)($member)->patchJson("/api/v1/branches/{$branch->id}", ['name' => 'X'])->assertApiError(403, 'forbidden');
    ($this->client)($member)->putJson("/api/v1/branches/{$mine->id}/accounts", ['account_ids' => [$own->id]])->assertOk();
    expect([$own->refresh()->branch_id, $this->account->refresh()->branch_id])->toBe([$mine->id, $branch->id]);
});

it('shows the others the side of a transfer they see, with its branch, and nothing of the private one', function () {
    $branch = companyBranch($this->workspace);
    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private', 'name' => 'Secret box'], as: $member);
    $till = Accounts::make($this->workspace, ['name' => 'Shop till'], as: $member);
    $sides = Transactions::transfer($this->workspace, $hidden, $till, 777700, data: ['branch_id' => $branch->id], as: $member);
    $listed = fn ($user) => ($this->client)($user)->getJson("/api/v1/transactions?filter[branch_id]={$branch->id}")->assertOk()->assertContract();
    $seen = $listed(null);
    expect($seen->json('data.*.account.id'))->toBe([$till->id])
        ->and($seen->json('data.0.branch_id'))->toBe($branch->id)
        ->and($seen->json('data.0.counterpart.is_hidden'))->toBeTrue()
        ->and(json_encode([$seen->json(), ($this->client)()->getJson('/api/v1/branches/summary')->json(), ($this->client)()->getJson('/api/v1/activity?limit=100')->json()]))->not->toContain($hidden->id)->not->toContain('Secret');
    expect($listed($member)->json('data.0.branch_id'))->toBe($branch->id);
    // Money that only moved is not in the sums of a branch, whoever asks.
    foreach ([null, $member] as $user) {
        ($this->client)($user)->getJson('/api/v1/branches/summary')->assertOk()->assertJsonPath('data.branches.0.flow.in.amount', 0)->assertJsonPath('data.branches.0.flow.out.amount', 0);
    }
});

it('keeps everything inside the workspace, and is for companies only', function () {
    $branch = companyBranch($this->workspace);
    $path = "/api/v1/branches/{$branch->id}";
    $other = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP']);
    Features::enable($other, 'branches');
    $theirs = Tenants::as($this, $other->owner, $other);
    $theirs->getJson('/api/v1/branches')->assertOk()->assertJsonPath('data', []);
    $theirs->getJson('/api/v1/branches/summary')->assertOk()->assertJsonPath('data.branches', []);
    foreach ([['patchJson', $path, ['name' => 'X']], ['putJson', "{$path}/accounts", ['account_ids' => []]], ['deleteJson', $path, []]] as [$method, $url, $body]) {
        $theirs->{$method}($url, $body)->assertApiError(404, 'not_found');
    }
    $own = companyBranch($other)->id;
    $theirs->putJson("/api/v1/branches/{$own}/accounts", ['account_ids' => [$this->account->id]])->assertValidationFailed(['account_ids.0']);
    $theirs->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => Accounts::make($other)->id, 'amount' => money(1), 'branch_id' => $branch->id])->assertValidationFailed(['branch_id']);

    Features::disable($this->workspace, 'branches');
    ($this->client)()->getJson('/api/v1/branches')->assertApiError(403, 'module_disabled')->assertContract();
    $personal = Tenants::workspace();
    $client = Tenants::as($this, $personal->owner, $personal);
    $client->getJson('/api/v1/me/capabilities')->assertOk()->assertJsonPath('modules.branches.state', 'unavailable')->assertJsonPath('modules.departments.state', 'unavailable');
    $client->getJson('/api/v1/branches')->assertStatus(403);
});

it('takes a branch for an entry while the module is on, and finds its transactions', function () {
    $branch = companyBranch($this->workspace);
    $body = fn (string $id) => ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(1), 'branch_id' => $id];
    $id = ($this->client)()->postJson('/api/v1/transactions', $body(strtoupper($branch->id)))->assertCreated()->assertContract()->assertJsonPath('data.branch_id', $branch->id)->json('data.id');
    ($this->client)()->postJson('/api/v1/transactions', $body('01jabcdefghjkmnpqrstvwxyz1'))->assertValidationFailed(['branch_id'])->assertContract();
    // The API puts in nothing by itself, also for an account of a branch.
    ($this->client)()->putJson("/api/v1/branches/{$branch->id}/accounts", ['account_ids' => [$this->account->id]])->assertOk();
    expect(Transactions::expense($this->workspace, $this->account)->branch_id)->toBeNull();

    $member = Tenants::member($this->workspace);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    $private = Transactions::expense($this->workspace, $hidden, data: ['branch_id' => $branch->id], as: $member)->id;
    $found = fn ($user) => ($this->client)($user)->getJson('/api/v1/transactions?filter[branch_id]='.strtoupper($branch->id))->assertOk()->assertContract()->json('data.*.id');
    expect($found(null))->toBe([$id])->and($found($member))->toBe([$private, $id]);
    ($this->client)()->getJson('/api/v1/transactions?filter[branch_id]=x')->assertValidationFailed(['filter.branch_id'])->assertContract();

    // Nothing new on an archived one, and what it has it keeps, also without the module.
    ($this->client)()->patchJson("/api/v1/branches/{$branch->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->postJson('/api/v1/transactions', $body($branch->id))->assertValidationFailed(['branch_id']);
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(3)])->assertOk()->assertJsonPath('data.branch_id', $branch->id);
    Features::disable($this->workspace, 'branches');
    ($this->client)()->patchJson("/api/v1/transactions/{$id}", ['amount' => money(5)])->assertOk()->assertJsonPath('data.branch_id', $branch->id);
    ($this->client)()->postJson('/api/v1/transactions', $body($branch->id))->assertValidationFailed(['branch_id']);
});

it('says nothing about a private account of somebody else', function () {
    $branch = companyBranch($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $hidden = Accounts::make($this->workspace, ['visibility' => 'private', 'name' => 'Secret box'], as: $admin);
    $path = "/api/v1/branches/{$branch->id}";
    ($this->client)($admin)->putJson("{$path}/accounts", ['account_ids' => [$hidden->id]])->assertOk()->assertJsonPath('data.accounts.0.name', 'Secret box');

    // The owner does not see it, cannot name it, and takes nothing out that they do not see.
    ($this->client)()->getJson('/api/v1/branches')->assertOk()->assertJsonPath('data.0.accounts', []);
    ($this->client)()->putJson("{$path}/accounts", ['account_ids' => [$hidden->id]])->assertValidationFailed(['account_ids.0']);
    ($this->client)()->putJson("{$path}/accounts", ['account_ids' => [$this->account->id]])->assertOk()->assertJsonPath('data.accounts.*.name', ['Till']);
    expect($hidden->refresh()->branch_id)->toBe($branch->id);
    ($this->client)()->deleteJson($path)->assertApiError(409, 'branch_in_use');

    Transactions::expense($this->workspace, $hidden, 777700, ['branch_id' => $branch->id, 'description' => 'Secret gift'], as: $admin);
    $log = json_encode(($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json());
    expect($log)->not->toContain($hidden->id)->not->toContain('Secret')->not->toContain('7777')->toContain('branch.created')
        ->and(json_encode(($this->client)($admin)->getJson('/api/v1/activity?limit=100')->json()))->toContain($hidden->id);
    ($this->client)()->getJson('/api/v1/branches/summary')->assertJsonPath('data.branches.0.flow.out.amount', 0);
    ($this->client)($admin)->getJson('/api/v1/branches/summary')->assertJsonPath('data.branches.0.flow.out.amount', 777700);
});

it('deletes none that something points at, also something private', function (Closure $use) {
    $branch = companyBranch($this->workspace);
    $use->call($this, $branch);
    ($this->client)()->deleteJson("/api/v1/branches/{$branch->id}")->assertApiError(409, 'branch_in_use')->assertContract();
})->with([
    'an account' => [fn ($branch) => ($this->client)()->putJson("/api/v1/branches/{$branch->id}/accounts", ['account_ids' => [$this->account->id]])->assertOk()],
    'a transfer' => [fn ($branch) => Transactions::transfer($this->workspace, $this->account, Accounts::make($this->workspace), data: ['branch_id' => $branch->id])],
    'a private expense' => [function ($branch) {
        $member = Tenants::member($this->workspace);
        Transactions::expense($this->workspace, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member), data: ['branch_id' => $branch->id], as: $member);
    }],
]);

it('is in the capabilities only while it is on', function () {
    $read = fn () => ($this->client)()->getJson('/api/v1/me/capabilities')->assertOk()->assertContract()->json();
    $on = $read();
    expect(collect($on['nav'])->firstWhere('key', 'branches'))->toMatchArray(['route' => '/app/branches', 'icon' => 'store'])->and($on['fields']['transaction.branch'])->toBeTrue();
    Features::disable($this->workspace, 'branches');
    $off = $read();
    expect(json_encode($off['nav']))->not->toContain('branches')->and($off['fields']['transaction.branch'])->toBeFalse();
});

it('keeps a purchase of a branch out of instalments, which would lose the branch', function () {
    $workspace = Tenants::workspace(attributes: ['type' => 'business', 'base_currency' => 'EGP']);
    Features::enable($workspace, 'branches', 'scheduled');
    $card = Accounts::make($workspace, ['type' => 'credit_card']);
    $move = fn (array $of) => Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/scheduled-items', ['kind' => 'card_installment', 'title' => 'Fridge', 'account_id' => $card->id,
        'purchase_id' => Transactions::expense($workspace, $card, 9000, $of)->id, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2030-04-15', 'total_occurrences' => 3]]);
    $move(['branch_id' => companyBranch($workspace)->id])->assertValidationFailed(['purchase_id']);
    $move([])->assertCreated();
});
