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
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, ['name' => 'Wallet'], 100000);
    $this->food = categoryOf($this->workspace);
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace);
    $this->record = fn (array $data = [], $user = null) => ($this->client)($user)->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(4500), ...$data]);
    $this->patch = fn (string $id, array $data, $user = null) => ($this->client)($user)->patchJson("/api/v1/transactions/{$id}", $data);
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('records an expense, shows it, changes it and voids it', function () {
    $contact = contactOf($this->workspace, 'Cafe');
    $created = ($this->record)([
        'occurred_on' => '2026-03-14', 'description' => 'قهوة', 'contact_id' => $contact->id, 'lines' => [['category_id' => $this->food->id, 'note' => 'two cups']],
        'tag_ids' => [tagOf($this->workspace, 'work')->id],
    ])->assertCreated()->assertContract()
        ->assertJsonPath('data.type', 'expense')->assertJsonPath('data.direction', 'out')->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.account', ['id' => $this->account->id, 'name' => 'Wallet', 'type' => 'cash'])
        ->assertJsonPath('data.amount', money(4500))->assertJsonPath('data.base_amount', money(4500))
        ->assertJsonPath('data.fx_rate', '1.00000000')->assertJsonPath('data.fx_typed', null)
        ->assertJsonPath('data.occurred_on', '2026-03-14')->assertJsonPath('data.description', 'قهوة')
        ->assertJsonPath('data.contact', ['id' => $contact->id, 'name' => 'Cafe'])
        ->assertJsonPath('data.lines.0.category.name', 'Food')->assertJsonPath('data.lines.0.amount', money(4500))->assertJsonPath('data.lines.0.note', 'two cups')
        ->assertJsonPath('data.tags.0.name', 'work')->assertJsonPath('data.counterpart', null)
        ->assertJsonPath('data.source', 'manual')->assertJsonPath('data.visibility', 'workspace')->assertJsonPath('data.owner_user_id', null)
        ->assertJsonPath('data.created_by.id', $this->owner->id)->assertJsonPath('data.in_use_by', null)
        ->assertJsonPath('data.can', ['update' => true, 'post' => false, 'submit' => false, 'void' => true, 'delete' => false]);
    $id = $created->json('data.id');
    expect(balanceOf($this->account))->toBe(95500);

    ($this->client)()->getJson("/api/v1/transactions/{$id}")->assertOk()->assertContract()->assertJsonPath('data', $created->json('data'));

    $changed = ($this->patch)($id, ['amount' => money(5000), 'description' => 'Coffee', 'contact_id' => null, 'tag_ids' => []])->assertOk()->assertContract()
        ->assertJsonPath('data.amount', money(5000))->assertJsonPath('data.contact', null)->assertJsonPath('data.tags', [])
        // The line is the same one, with the new amount.
        ->assertJsonPath('data.lines.0.id', $created->json('data.lines.0.id'))->assertJsonPath('data.lines.0.amount', money(5000))->assertJsonPath('data.lines.0.category.id', $this->food->id);
    expect(balanceOf($this->account))->toBe(95000)->and($changed->json('data.updated_at'))->toBe($created->json('data.updated_at'));

    ($this->client)()->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'Paid by Mona'])->assertOk()->assertContract()
        ->assertJsonPath('data.status', 'void')->assertJsonPath('data.void_reason', 'Paid by Mona')
        ->assertJsonPath('data.can', ['update' => false, 'post' => false, 'submit' => false, 'void' => false, 'delete' => false]);
    expect(balanceOf($this->account))->toBe(100000);

    $log = logOf($this->workspace, $id);
    expect($log->pluck('action')->all())->toBe(['transaction.created', 'transaction.tags_changed', 'transaction.updated', 'transaction.tags_changed', 'transaction.voided'])
        ->and($log[2]->changes)->toHaveKey('lines')->and($log[2]->changes['description'])->toEqual(['old' => 'قهوة', 'new' => 'Coffee']);
});

it('adds an income to the balance', function () {
    $salary = categoryOf($this->workspace, 'Salary', Category::INCOME);
    ($this->record)(['type' => 'income', 'lines' => [['category_id' => $salary->id]]])->assertCreated()->assertContract()->assertJsonPath('data.direction', 'in');
    expect(balanceOf($this->account))->toBe(104500);
});

it('takes today in the timezone of the workspace', function () {
    Carbon::setTestNow('2026-03-31 22:30:00'); // Already 1 April in Cairo.
    ($this->record)()->assertCreated()->assertJsonPath('data.occurred_on', '2026-04-01');
    ($this->record)(['occurred_on' => '2026-04-01'])->assertCreated();
    ($this->record)(['occurred_on' => '2026-04-02'])->assertValidationFailed(['occurred_on'])->assertContract();
    ($this->record)(['occurred_on' => '2026-04-02', 'status' => 'pending'])->assertCreated()->assertJsonPath('data.status', 'pending');
    ($this->record)(['occurred_on' => '2027-04-02', 'status' => 'draft'])->assertCreated()->assertJsonPath('data.status', 'draft');
});

it('refuses what cannot be a transaction', function (array $change, string $field) {
    ($this->record)($change)->assertValidationFailed([$field])->assertContract();
    expect(balanceOf($this->account))->toBe(100000);
})->with([
    'no type' => [['type' => null], 'type'],
    'a transfer' => [['type' => 'transfer'], 'type'],
    'no account' => [['account_id' => null], 'account_id'],
    'an account that is no id' => [['account_id' => ['x']], 'account_id'],
    'an unknown account' => [['account_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'account_id'],
    'nothing' => [['amount' => money(0)], 'amount'],
    'less than nothing' => [['amount' => money(-1)], 'amount'],
    'a float' => [['amount' => ['amount' => 1.5, 'currency' => 'EGP']], 'amount'],
    'more than fits' => [['amount' => money(1_000_000_000_000_000)], 'amount'],
    'another currency than the account' => [['amount' => money(100, 'USD')], 'amount'],
    'an unknown currency' => [['amount' => money(100, 'XXX')], 'amount.currency'],
    'a day that is none' => [['occurred_on' => '2026-02-30'], 'occurred_on'],
    'the year zero' => [['occurred_on' => '0000-01-01'], 'occurred_on'],
    'a long description' => [['description' => str_repeat('ا', 501)], 'description'],
    'a NUL byte' => [['description' => "a\0b"], 'description'],
    'an unknown contact' => [['contact_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'contact_id'],
    'an unknown tag' => [['tag_ids' => ['01jabcdefghjkmnpqrstvwxyz0']], 'tag_ids'],
    'too many tags' => [['tag_ids' => array_fill(0, 21, '01jabcdefghjkmnpqrstvwxyz0')], 'tag_ids'],
    'void from the start' => [['status' => 'void'], 'status'],
    'a source' => [['source' => 'import'], 'source'],
    'a direction' => [['direction' => 'in'], 'direction'],
    'an owner' => [['owner_user_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'owner_user_id'],
    'a project' => [['lines' => [['project_id' => '01jabcdefghjkmnpqrstvwxyz0']]], 'lines.0.project_id'],
    'a branch' => [['branch_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'branch_id'],
    'lines that are no list' => [['lines' => ['a' => []]], 'lines'],
    'lines that are no lines' => [['lines' => ['a']], 'lines.0'],
    'a line with an id' => [['lines' => [['id' => '01jabcdefghjkmnpqrstvwxyz0']]], 'lines.0.id'],
    'an unknown category' => [['lines' => [['category_id' => '01jabcdefghjkmnpqrstvwxyz0']]], 'lines.0.category_id'],
    'a line of nothing' => [['lines' => [['amount' => money(4500)], ['amount' => money(0)]]], 'lines.1.amount'],
    'a line without its amount' => [['lines' => [['amount' => money(4500)], []]], 'lines.1.amount'],
    'a line in another currency' => [['lines' => [['amount' => money(4500, 'USD')]]], 'lines.0.amount'],
    'lines that are too little' => [['lines' => [['amount' => money(4000)], ['amount' => money(499)]]], 'lines'],
    'lines that are too much' => [['lines' => [['amount' => money(4501)]]], 'lines'],
    'a rate for the base currency' => [['fx_typed' => ['rate' => '1', 'per' => 'EGP']], 'fx_typed'],
]);

it('refuses a category of the other kind, and changing the type under one', function () {
    $salary = categoryOf($this->workspace, 'Salary', Category::INCOME);
    ($this->record)(['lines' => [['category_id' => $salary->id]]])->assertValidationFailed(['lines.0.category_id'])->assertContract();

    $id = ($this->record)(['lines' => [['category_id' => $this->food->id]]])->json('data.id');
    ($this->patch)($id, ['type' => 'income'])->assertValidationFailed(['lines.0.category_id'])->assertContract();
    ($this->patch)($id, ['type' => 'income', 'lines' => [['category_id' => $salary->id]]])->assertOk()->assertContract()->assertJsonPath('data.direction', 'in');
    expect(balanceOf($this->account))->toBe(104500);
});

it('splits a transaction, and keeps the lines that stay', function () {
    $fuel = categoryOf($this->workspace, 'Fuel');
    $created = ($this->record)(['amount' => money(1000), 'lines' => [
        ['category_id' => $this->food->id, 'amount' => money(700)], ['category_id' => $fuel->id, 'amount' => money(300), 'note' => 'half a tank'],
    ]])->assertCreated()->assertContract();
    [$first, $second] = $created->json('data.lines');
    $id = $created->json('data.id');

    // The amount alone does not fit two lines any more.
    ($this->patch)($id, ['amount' => money(1200)])->assertValidationFailed(['lines'])->assertContract();
    // One stays as it is, one changes, one is new, in another order.
    $changed = ($this->patch)($id, ['amount' => money(1200), 'lines' => [['amount' => money(100)], ['id' => $second['id'], 'amount' => money(400)], ['id' => $first['id']]]])
        ->assertOk()->assertContract()->json('data.lines');
    expect(array_column($changed, 'id'))->toBe([$changed[0]['id'], $second['id'], $first['id']])
        ->and($changed[0]['id'])->not->toBeIn([$first['id'], $second['id']])
        ->and($changed[1])->toMatchArray(['note' => 'half a tank', 'amount' => money(400)])->and($changed[1]['category']['name'])->toBe('Fuel')
        ->and($changed[2]['amount'])->toBe(money(700));

    ($this->patch)($id, ['lines' => [['id' => $first['id'], 'amount' => money(600)], ['id' => $first['id'], 'amount' => money(600)]]])->assertValidationFailed(['lines.1.id'])->assertContract();
    ($this->patch)($id, ['lines' => [['id' => '01jabcdefghjkmnpqrstvwxyz0']]])->assertValidationFailed(['lines.0.id']);
    // Down to one: it has the whole amount again.
    ($this->patch)($id, ['lines' => [['id' => $first['id']]]])->assertOk()->assertJsonPath('data.lines.0.amount', money(1200))->assertJsonCount(1, 'data.lines');
    expect(balanceOf($this->account))->toBe(98800);
});

it('changes nothing and logs nothing when nothing is different', function () {
    $data = ['occurred_on' => '2026-03-14', 'description' => 'Lunch', 'lines' => [['category_id' => $this->food->id]], 'tag_ids' => [tagOf($this->workspace, 'work')->id]];
    $created = ($this->record)($data);
    $id = $created->json('data.id');
    $logged = logOf($this->workspace, $id)->count();
    Carbon::setTestNow('2026-03-15 11:00:00');
    ($this->patch)($id, ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(4500), 'visibility' => 'workspace', ...$data, 'lines' => [['id' => $created->json('data.lines.0.id'), 'category_id' => $this->food->id]]])
        ->assertOk()->assertJsonPath('data', $created->json('data'));
    ($this->patch)($id, [])->assertOk()->assertJsonPath('data', $created->json('data'));
    expect(logOf($this->workspace, $id))->toHaveCount($logged);
});

it('moves a transaction to another account', function () {
    $bank = Accounts::make($this->workspace, ['type' => 'bank', 'name' => 'Bank']);
    $id = ($this->record)()->json('data.id');
    ($this->patch)($id, ['account_id' => $bank->id, 'amount' => money(5000)])->assertOk()->assertContract()->assertJsonPath('data.account.id', $bank->id);
    expect(balanceOf($this->account))->toBe(100000)->and(balanceOf($bank))->toBe(-5000);
});

it('refuses an account, a contact or a category that is archived or gone, but keeps what a transaction has', function () {
    $contact = contactOf($this->workspace);
    $id = ($this->record)(['contact_id' => $contact->id, 'lines' => [['category_id' => $this->food->id]]])->json('data.id');
    ($this->client)()->postJson("/api/v1/accounts/{$this->account->id}/archive")->assertOk();
    ($this->client)()->patchJson("/api/v1/categories/{$this->food->id}", ['is_archived' => true])->assertOk();
    ($this->client)()->patchJson("/api/v1/contacts/{$contact->id}", ['is_archived' => true])->assertOk();

    ($this->record)()->assertValidationFailed(['account_id'])->assertContract();
    ($this->patch)($id, ['amount' => money(4000), 'contact_id' => $contact->id, 'account_id' => $this->account->id, 'lines' => [['category_id' => $this->food->id]]])->assertOk()->assertContract();
    ($this->client)()->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertOk();
    $other = Accounts::make($this->workspace);
    ($this->record)(['account_id' => $other->id, 'contact_id' => $contact->id])->assertValidationFailed(['contact_id']);
    ($this->record)(['account_id' => $other->id, 'lines' => [['category_id' => $this->food->id]]])->assertValidationFailed(['lines.0.category_id']);
});

it('answers the same for what is in another workspace as for what is nowhere', function () {
    $other = Tenants::workspace($this->owner, ['base_currency' => 'EGP']);
    $theirs = Accounts::make($other);
    $transaction = Transactions::expense($other, $theirs);
    $none = '01jabcdefghjkmnpqrstvwxyz0';

    foreach (['account_id' => $theirs->id, 'contact_id' => contactOf($other)->id] as $field => $id) {
        $message = ($this->record)([$field => $none])->json('error');
        expect(($this->record)([$field => $id])->assertValidationFailed([$field])->json('error'))->toBe($message);
    }
    ($this->record)(['lines' => [['category_id' => categoryOf($other)->id]]])->assertValidationFailed(['lines.0.category_id']);
    ($this->record)(['tag_ids' => [tagOf($other, 'x')->id]])->assertValidationFailed(['tag_ids']);

    $url = "/api/v1/transactions/{$transaction->id}";
    ($this->client)()->getJson($url)->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->patchJson($url, ['description' => 'x'])->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->deleteJson($url)->assertApiError(404, 'not_found')->assertContract();
    foreach (['post', 'submit', 'void'] as $action) {
        ($this->client)()->postJson("{$url}/{$action}", $action === 'void' ? ['reason' => 'x'] : [])->assertApiError(404, 'not_found')->assertContract();
    }
    expect(($this->client)()->getJson('/api/v1/transactions')->json('data'))->toBe([])
        ->and(stored($other, $transaction)->description)->toBeNull();
    // Who is no member gets nowhere.
    ($this->client)(Tenants::member($other))->getJson('/api/v1/transactions')->assertStatus(403);
});

it('lets members change what they recorded, managers what is shared, and viewers nothing', function () {
    $member = Tenants::member($this->workspace);
    $colleague = Tenants::member($this->workspace);
    $admin = Tenants::member($this->workspace, Role::ADMIN);
    $viewer = Tenants::member($this->workspace, Role::VIEWER);
    $id = ($this->record)([], $member)->assertCreated()->json('data.id');
    $none = ['update' => false, 'post' => false, 'submit' => false, 'void' => false, 'delete' => false];

    foreach ([$colleague, $viewer] as $user) {
        ($this->client)($user)->getJson("/api/v1/transactions/{$id}")->assertOk()->assertContract()->assertJsonPath('data.can', $none);
        ($this->patch)($id, ['description' => 'x'], $user)->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($user)->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($user)->postJson("/api/v1/transactions/{$id}/post")->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($user)->postJson("/api/v1/transactions/{$id}/submit")->assertApiError(403, 'forbidden')->assertContract();
        ($this->client)($user)->deleteJson("/api/v1/transactions/{$id}")->assertApiError(403, 'forbidden')->assertContract();
    }
    ($this->record)([], $viewer)->assertApiError(403, 'forbidden')->assertContract();
    ($this->patch)($id, ['description' => 'mine'], $member)->assertOk();
    ($this->patch)($id, ['description' => 'managed'], $admin)->assertOk()->assertJsonPath('data.can.void', true);

    // A role with nothing about transactions does not even see that they are there.
    $stranger = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Categories only', ['categories.view']));
    ($this->client)($stranger)->getJson('/api/v1/transactions')->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($stranger)->getJson("/api/v1/transactions/{$id}")->assertApiError(403, 'forbidden');
});

it('gives a role what its permissions say and no more', function (string $permission, array $can, array $canOnTheirOwn) {
    $theirs = Transactions::expense($this->workspace, $this->account, 1000)->id;
    $user = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Narrow', ['accounts.view', 'transactions.view', $permission]));
    // Recorded for them, so they need no right for it.
    $own = fn (string $status) => Transactions::expense($this->workspace, $this->account, 1000, ['status' => $status], $user)->id;
    $status = fn (string $method, string $path, array $data = []) => ($this->client)($user)->json($method, "/api/v1/transactions{$path}", $data)->assertContract()->status();

    expect($status('POST', '', ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(1)]))->toBe(in_array('create', $can, true) ? 201 : 403)
        ->and($status('PATCH', "/{$theirs}", ['description' => 'x']))->toBe(in_array('update', $can, true) ? 200 : 403)
        ->and($status('POST', "/{$theirs}/void", ['reason' => 'x']))->toBe(in_array('void', $can, true) ? 200 : 403)
        ->and($status('PATCH', "/{$own('posted')}", ['description' => 'x']))->toBe(in_array('update', $canOnTheirOwn, true) ? 200 : 403)
        ->and($status('POST', "/{$own('draft')}/post"))->toBe(in_array('update', $canOnTheirOwn, true) ? 200 : 403)
        ->and($status('POST', "/{$own('posted')}/void", ['reason' => 'x']))->toBe(in_array('delete', $canOnTheirOwn, true) ? 200 : 403)
        ->and($status('DELETE', "/{$own('draft')}"))->toBe(in_array('delete', $canOnTheirOwn, true) ? 204 : 403);
    $shown = ($this->client)($user)->getJson("/api/v1/transactions/{$own('draft')}")->assertOk()->json('data.can');
    expect([$shown['update'], $shown['delete']])->toBe([in_array('update', $canOnTheirOwn, true), in_array('delete', $canOnTheirOwn, true)]);
})->with([
    'create' => ['transactions.create', ['create'], []],
    'update' => ['transactions.update', [], ['update']],
    'delete' => ['transactions.delete', [], ['delete']],
    'manage' => ['transactions.manage', [], []],
]);

it('keeps the Idempotency-Keys of two members apart', function () {
    $member = Tenants::member($this->workspace);
    $send = fn ($user) => ($this->client)($user)->withHeader('Idempotency-Key', 'same')->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(100)])->assertCreated();
    $first = $send($this->owner)->json('data.id');
    $second = $send($member)->assertHeaderMissing('Idempotency-Replayed')->json('data.id');
    expect($second)->not->toBe($first)->and(balanceOf($this->account))->toBe(99800)
        ->and($send($member)->assertHeader('Idempotency-Replayed', 'true')->json('data.id'))->toBe($second)
        ->and($send($this->owner)->json('data.id'))->toBe($first)->and(balanceOf($this->account))->toBe(99800);
});

it('records once for one Idempotency-Key', function () {
    $body = ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => money(4500)];
    $client = ($this->client)()->withHeader('Idempotency-Key', 'one');
    $first = $client->postJson('/api/v1/transactions', $body)->assertCreated();
    $client->postJson('/api/v1/transactions', $body)->assertCreated()->assertContract()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));
    $client->postJson('/api/v1/transactions', [...$body, 'amount' => money(1)])->assertApiError(422, 'idempotency_key_reused')->assertContract();
    expect(balanceOf($this->account))->toBe(95500);

    $id = $first->json('data.id');
    $client->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertOk();
    $client->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    // Every route that moves money knows the header.
    foreach (['transactions/transfer', 'transactions/bulk', "transactions/{$id}/post", "transactions/{$id}/submit", 'templates/'.$id.'/use'] as $path) {
        ($this->client)()->withHeader('Idempotency-Key', str_repeat('x', 256))->postJson("/api/v1/{$path}")->assertValidationFailed(['Idempotency-Key']);
    }
});

it('keeps a sum that has become too large for a client from being recorded', function () {
    $rich = Accounts::make($this->workspace, [], 9_007_199_254_740_000);
    ($this->record)(['type' => 'income', 'account_id' => $rich->id, 'amount' => money(1000)])->assertApiError(422, 'balance_out_of_range')->assertContract();
    expect(($this->client)()->getJson("/api/v1/transactions?filter[account_id]={$rich->id}")->json('data'))->toBe([]);
});

it('gives every row its fingerprint and follows it on a change', function () {
    $id = ($this->record)(['description' => 'Coffee'])->json('data.id');
    $before = stored($this->workspace, $id)->fingerprint;
    expect($before)->toMatch('/\A[0-9a-f]{64}\z/')->and(stored($this->workspace, ($this->record)(['description' => 'COFFEE'])->json('data.id'))->fingerprint)->toBe($before);
    ($this->patch)($id, ['amount' => money(1)]);
    expect(stored($this->workspace, $id)->fingerprint)->not->toBe($before);
});
