<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->member = Tenants::member($this->workspace);
    $this->account = Accounts::make($this->workspace, [], 10000);
    $this->food = categoryOf($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->coffee = fn (): array => ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(4500), 'description' => 'Coffee', 'lines' => [['category_id' => $this->food->id]]];
    $this->save = fn (array $data = [], $user = null) => ($this->client)($user)->postJson('/api/v1/templates', ['name' => 'Coffee', 'payload' => ($this->coffee)(), ...$data]);
    $this->use = fn (string $id, array $with = [], $user = null) => ($this->client)($user)->postJson("/api/v1/templates/{$id}/use", $with);
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('is saved, shown, changed and deleted', function () {
    $created = ($this->save)()->assertCreated()->assertContract()
        ->assertJsonPath('data.is_shared', false)->assertJsonPath('data.is_favorite', false)->assertJsonPath('data.can', ['update' => true, 'share' => true, 'delete' => true])
        ->assertJsonPath('data.payload.account_id', $this->account->id)->assertJsonPath('data.payload.amount', money(4500));
    $url = '/api/v1/templates/'.$created->json('data.id');
    ($this->client)()->getJson($url)->assertOk()->assertContract()->assertJsonPath('data', fn (array $data) => $data == $created->json('data'));
    ($this->client)()->patchJson($url, ['name' => 'قهوة', 'is_favorite' => true, 'sort' => 7])->assertOk()->assertContract()->assertJsonPath('data.name', 'قهوة')->assertJsonPath('data.is_favorite', true)->assertJsonPath('data.sort', 7)->assertJsonPath('data.payload.description', 'Coffee');
    // A payload is sent as a whole.
    ($this->client)()->patchJson($url, ['payload' => ['type' => 'income']])->assertOk()->assertContract()->assertJsonPath('data.payload', ['type' => 'income']);
    $logged = logOf($this->workspace, $created->json('data.id'))->count();
    ($this->client)()->patchJson($url, ['name' => 'قهوة'])->assertOk();
    expect(logOf($this->workspace, $created->json('data.id')))->toHaveCount($logged);
    ($this->client)()->deleteJson($url)->assertNoContent()->assertContract();
    ($this->client)()->getJson($url)->assertApiError(404, 'not_found')->assertContract();
    expect(logOf($this->workspace, $created->json('data.id'))->pluck('private_to')->unique()->all())->toBe([$this->workspace->owner_id]);
});

it('records what it says today, or what the request says instead', function () {
    $id = ($this->save)()->json('data.id');
    $used = ($this->use)($id)->assertCreated()->assertContract()->assertJsonPath('data.occurred_on', '2026-03-15')->assertJsonPath('data.source', 'template')->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.lines.0.category.id', $this->food->id)->assertJsonPath('data.description', 'Coffee');
    expect(stored($this->workspace, $used->json('data.id'))->source_ref)->toBe($id);
    ($this->use)($id, ['amount' => money(5000), 'occurred_on' => '2026-03-01', 'description' => null, 'status' => 'draft'])->assertCreated()->assertContract()
        ->assertJsonPath('data.amount', money(5000))->assertJsonPath('data.lines.0.amount', money(5000))->assertJsonPath('data.occurred_on', '2026-03-01')->assertJsonPath('data.description', null)->assertJsonPath('data.status', 'draft');
    expect(balanceOf($this->account))->toBe(5500);
    ($this->use)($id, ['type' => 'income'])->assertValidationFailed(['type'])->assertContract();
    ($this->use)($id, ['type' => 'expense', 'status' => 'draft'])->assertCreated();

    // It may leave everything open but the type.
    $open = ($this->save)(['payload' => ['type' => 'expense']])->assertCreated()->assertContract()->json('data.id');
    ($this->use)($open)->assertValidationFailed(['account_id', 'amount'])->assertContract();
    ($this->use)($open, ['account_id' => $this->account->id, 'amount' => money(1)])->assertCreated();
    ($this->use)($open, ['account_id' => $this->account->id, 'amount' => money(1), 'source_ref' => 'x'])->assertValidationFailed(['source_ref']);
});

it('records transfers and splits', function () {
    $bank = Accounts::make($this->workspace);
    $id = ($this->save)(['payload' => ['type' => 'transfer', 'from_account_id' => $this->account->id, 'to_account_id' => $bank->id, 'amount' => money(1000)]])->assertCreated()->assertContract()->json('data.id');
    ($this->use)($id)->assertCreated()->assertContract()->assertJsonPath('data.type', 'transfer')->assertJsonPath('data.counterpart.account.id', $bank->id);
    ($this->use)($id, ['amount' => money(300)])->assertCreated()->assertJsonPath('data.counterpart.amount', money(300));
    expect(balanceOf($bank))->toBe(1300);

    $split = ($this->save)(['payload' => [...($this->coffee)(), 'lines' => [['category_id' => $this->food->id, 'amount' => money(4000)], ['amount' => money(500)]]]])->assertCreated()->json('data.id');
    ($this->use)($split)->assertCreated()->assertJsonCount(2, 'data.lines');
    ($this->use)($split, ['amount' => money(5000)])->assertValidationFailed(['lines'])->assertContract();
});

it('keeps its lines in their order', function () {
    $lines = [['amount' => money(1000)], ['note' => 'tip', 'amount' => money(500)], ['category_id' => $this->food->id, 'amount' => money(3000)]];
    $created = ($this->save)(['payload' => [...($this->coffee)(), 'lines' => $lines]])->assertCreated()->assertContract();
    expect($created->json('data.payload.lines'))->toEqual($lines);
    ($this->use)($created->json('data.id'))->assertCreated()->assertJsonPath('data.lines.*.amount.amount', [1000, 500, 3000])
        ->assertJsonPath('data.lines.0.category', null)->assertJsonPath('data.lines.1.note', 'tip')->assertJsonPath('data.lines.2.category.id', $this->food->id);

    // One line without anything is no line. Among others it is a part without an amount.
    foreach ([[[]], [['category_id' => null]]] as $nothing) {
        $id = ($this->save)(['payload' => [...($this->coffee)(), 'lines' => $nothing]])->assertCreated()->assertContract()->assertJsonMissingPath('data.payload.lines')->json('data.id');
        ($this->use)($id)->assertCreated()->assertJsonCount(1, 'data.lines');
    }
    ($this->save)(['payload' => [...($this->coffee)(), 'lines' => [[], ['category_id' => $this->food->id]]]])->assertValidationFailed(['payload.lines.0'])->assertContract();
    ($this->client)()->patchJson("/api/v1/templates/{$id}", ['payload' => [...($this->coffee)(), 'lines' => [['note' => 'x'], []]]])->assertValidationFailed(['payload.lines.1'])->assertContract();
});

it('asks what arrives when another amount is sent between two currencies', function () {
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD']);
    $id = ($this->save)(['payload' => ['type' => 'transfer', 'from_account_id' => $this->account->id, 'to_account_id' => $dollars->id, 'amount' => money(5000), 'received' => money(100, 'USD')]])->assertCreated()->json('data.id');
    ($this->use)($id)->assertCreated()->assertJsonPath('data.counterpart.amount', money(100, 'USD'));
    ($this->use)($id, ['amount' => money(5000)])->assertCreated()->assertJsonPath('data.counterpart.amount', money(100, 'USD'));
    ($this->use)($id, ['amount' => money(2500)])->assertValidationFailed(['received'])->assertContract();
    ($this->use)($id, ['amount' => money(2500), 'received' => money(50, 'USD')])->assertCreated()->assertJsonPath('data.counterpart.amount', money(50, 'USD'));
});

it('is not there for another workspace', function () {
    // The same person is the owner of both.
    $other = Tenants::workspace($this->workspace->owner, ['base_currency' => 'EGP']);
    $id = ($this->save)(['is_shared' => true])->assertCreated()->json('data.id');
    $url = "/api/v1/templates/{$id}";
    $client = fn () => Tenants::as($this, $this->workspace->owner, $other);
    $client()->getJson($url)->assertApiError(404, 'not_found')->assertContract();
    $client()->patchJson($url, ['name' => 'x'])->assertApiError(404, 'not_found')->assertContract();
    $client()->postJson("{$url}/use")->assertApiError(404, 'not_found')->assertContract();
    $client()->deleteJson($url)->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->getJson($url)->assertOk()->assertJsonPath('data.name', 'Coffee');
    expect(balanceOf($this->account))->toBe(10000);
});

it('once for one Idempotency-Key', function () {
    $id = ($this->save)()->json('data.id');
    $client = ($this->client)()->withHeader('Idempotency-Key', 'k');
    $client->postJson("/api/v1/templates/{$id}/use")->assertCreated();
    $client->postJson("/api/v1/templates/{$id}/use")->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    expect(balanceOf($this->account))->toBe(5500);
});

it('refuses what it cannot record later', function (Closure $payload, string $field) {
    ($this->save)(['payload' => $payload->call($this)])->assertValidationFailed([$field])->assertContract();
})->with([
    'no type' => [fn () => ['amount' => money(1)], 'payload.type'],
    'a type' => [fn () => ['type' => 'loan'], 'payload.type'],
    'a type that is a list' => [fn () => ['type' => ['expense']], 'payload.type'],
    'an account that is not there' => [fn () => ['type' => 'expense', 'account_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'payload.account_id'],
    'an account of another workspace' => [fn () => ['type' => 'expense', 'account_id' => Accounts::make(Tenants::workspace())->id], 'payload.account_id'],
    'somebody\'s private account' => [fn () => ['type' => 'expense', 'account_id' => Accounts::make($this->workspace, ['visibility' => 'private'], as: $this->member)->id], 'payload.account_id'],
    'a category of the other kind' => [fn () => ['type' => 'income', 'lines' => [['category_id' => $this->food->id]]], 'payload.lines.0.category_id'],
    'a contact that is not there' => [fn () => ['type' => 'income', 'contact_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'payload.contact_id'],
    'a tag that is not there' => [fn () => ['type' => 'income', 'tag_ids' => ['01jabcdefghjkmnpqrstvwxyz0']], 'payload.tag_ids'],
    'a project' => [fn () => ['type' => 'income', 'lines' => [['project_id' => '01jabcdefghjkmnpqrstvwxyz0']]], 'payload.lines.0.project_id'],
    'a day' => [fn () => ['type' => 'income', 'occurred_on' => '2026-03-01'], 'payload.occurred_on'],
    'a status' => [fn () => ['type' => 'income', 'status' => 'draft'], 'payload.status'],
    'fields of a transfer' => [fn () => ['type' => 'income', 'to_account_id' => $this->account->id], 'payload.to_account_id'],
]);

it('checks what it names again when it is used', function () {
    $id = ($this->save)()->json('data.id');
    ($this->client)()->patchJson("/api/v1/categories/{$this->food->id}", ['is_archived' => true])->assertOk();
    ($this->use)($id)->assertValidationFailed(['lines.0.category_id'])->assertContract();
    ($this->use)($id, ['lines' => [[]]])->assertCreated();
    ($this->client)()->postJson("/api/v1/accounts/{$this->account->id}/archive")->assertOk();
    ($this->use)($id, ['lines' => [[]]])->assertValidationFailed(['account_id'])->assertContract();
    // It can still be renamed, and keeps what it has.
    ($this->client)()->patchJson("/api/v1/templates/{$id}", ['name' => 'Tea', 'payload' => ($this->coffee)()])->assertOk();
});

it('is somebody\'s own until it is shared', function () {
    $mine = ($this->save)([], $this->member)->json('data.id');
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    foreach ([null, $admin] as $other) {
        ($this->client)($other)->getJson("/api/v1/templates/{$mine}")->assertStatus(404)->assertContract();
        ($this->client)($other)->patchJson("/api/v1/templates/{$mine}", ['name' => 'x'])->assertStatus(404);
        ($this->client)($other)->deleteJson("/api/v1/templates/{$mine}")->assertStatus(404);
        ($this->use)($mine, [], $other)->assertStatus(404)->assertContract();
        expect(($this->client)($other)->getJson('/api/v1/templates')->assertOk()->assertContract()->json('data'))->toBe([]);
    }
    ($this->client)($this->member)->patchJson("/api/v1/templates/{$mine}", ['is_shared' => true])->assertOk()->assertContract()->assertJsonPath('data.is_shared', true);
    ($this->use)($mine)->assertCreated()->assertJsonPath('data.created_by.id', $this->workspace->owner_id);
    // A manager changes and deletes it, and does not take it for themselves.
    ($this->client)($admin)->patchJson("/api/v1/templates/{$mine}", ['name' => 'Tea'])->assertOk()->assertJsonPath('data.can', ['update' => true, 'share' => false, 'delete' => true]);
    ($this->client)($admin)->patchJson("/api/v1/templates/{$mine}", ['is_shared' => false])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)(Tenants::member($this->workspace))->patchJson("/api/v1/templates/{$mine}", ['name' => 'x'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)(Tenants::member($this->workspace))->deleteJson("/api/v1/templates/{$mine}")->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($this->member)->patchJson("/api/v1/templates/{$mine}", ['is_shared' => false])->assertOk();
    ($this->client)()->getJson("/api/v1/templates/{$mine}")->assertStatus(404);

    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $shared = ($this->save)(['is_shared' => true])->assertCreated()->json('data.id');
    ($this->client)($viewer)->getJson("/api/v1/templates/{$shared}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'share' => false, 'delete' => false]);
    ($this->save)([], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->use)($shared, [], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    Tenants::as($this, $this->workspace->owner, Tenants::workspace($this->workspace->owner))->getJson("/api/v1/templates/{$shared}")->assertStatus(404);
});

it('names no private account when it is shared', function () {
    $secret = Accounts::make($this->workspace, ['name' => 'Secret', 'visibility' => 'private'], as: $this->member);
    $payload = [...($this->coffee)(), 'account_id' => $secret->id];
    ($this->save)(['payload' => $payload, 'is_shared' => true], $this->member)->assertValidationFailed(['payload.account_id'])->assertContract();
    $id = ($this->save)(['payload' => $payload], $this->member)->assertCreated()->json('data.id');
    ($this->use)($id, [], $this->member)->assertCreated()->assertJsonPath('data.visibility', 'private');
    ($this->client)($this->member)->patchJson("/api/v1/templates/{$id}", ['is_shared' => true])->assertValidationFailed(['payload.account_id'])->assertContract();

    // An account that is hidden later is forgotten by the shared ones, and kept by the owner's own.
    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$secret->id}", ['visibility' => 'workspace'])->assertOk();
    $shared = ($this->save)(['payload' => $payload, 'is_shared' => true])->assertCreated()->json('data.id');
    $transfer = ($this->save)(['payload' => ['type' => 'transfer', 'from_account_id' => $this->account->id, 'to_account_id' => $secret->id], 'is_shared' => true])->assertCreated()->json('data.id');
    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$secret->id}", ['visibility' => 'private'])->assertOk();
    expect(($this->client)()->getJson('/api/v1/templates')->assertOk()->assertContract()->getContent())->not->toContain($secret->id);
    ($this->client)()->getJson("/api/v1/templates/{$shared}")->assertJsonMissingPath('data.payload.account_id')->assertJsonPath('data.payload.amount', money(4500));
    ($this->client)()->getJson("/api/v1/templates/{$transfer}")->assertJsonPath('data.payload.from_account_id', $this->account->id)->assertJsonMissingPath('data.payload.to_account_id');
    ($this->client)($this->member)->getJson("/api/v1/templates/{$id}")->assertJsonPath('data.payload.account_id', $secret->id);
    // Everybody reads that the template has changed, and not which account it was.
    $log = logOf($this->workspace, $shared)->last();
    expect($log->action)->toBe('transaction_template.account_removed')->and($log->private_to)->toBeNull()->and(json_encode($log->changes))->not->toContain($secret->id);
});

it('lists them in their order, in pages, and filters', function () {
    $salary = categoryOf($this->workspace, 'Salary', Category::INCOME);
    $ids = array_map(fn (string $name) => ($this->save)(['name' => $name, 'is_shared' => $name === 'B', 'is_favorite' => $name === 'C', 'payload' => ['type' => 'income', 'lines' => [['category_id' => $salary->id]]]])->json('data.id'), ['A', 'B', 'C']);
    foreach ($ids as $place => $id) {
        ($this->client)()->patchJson("/api/v1/templates/{$id}", ['sort' => 3 - $place])->assertOk();
    }
    $page = ($this->client)()->getJson('/api/v1/templates?limit=2')->assertOk()->assertContract();
    expect($page->json('data.*.name'))->toBe(['C', 'B'])
        ->and(($this->client)()->getJson('/api/v1/templates?limit=2&cursor='.$page->json('meta.next_cursor'))->assertOk()->json('data.*.name'))->toBe(['A'])
        ->and(($this->client)()->getJson('/api/v1/templates?filter[is_favorite]=true')->json('data.*.name'))->toBe(['C'])
        ->and(($this->client)()->getJson('/api/v1/templates?filter[is_shared]=false')->json('data.*.name'))->toBe(['C', 'A'])
        ->and(($this->client)()->getJson('/api/v1/templates?filter[is_shared]=1')->json('data.*.name'))->toBe(['B']);
    ($this->client)()->getJson('/api/v1/templates?filter[is_shared]=x')->assertValidationFailed(['filter.is_shared'])->assertContract();
    ($this->client)()->getJson('/api/v1/templates?cursor=x')->assertValidationFailed(['cursor'])->assertContract();
    ($this->client)()->patchJson("/api/v1/templates/{$ids[0]}", ['sort' => -1])->assertValidationFailed(['sort']);
    ($this->save)(['name' => ''])->assertValidationFailed(['name'])->assertContract();
});
