<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';

// $this->member has a private account with an expense in it. Everybody else has the shared one.
beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->member = Tenants::member($this->workspace);
    $this->others = everybodyElse($this->workspace);
    $this->client = fn ($user) => Tenants::as($this, $user, $this->workspace);
    $this->secret = Accounts::make($this->workspace, ['name' => 'Secret savings', 'visibility' => 'private'], 90000, $this->member);
    $this->shared = Accounts::make($this->workspace, ['name' => 'House'], 10000);
    $this->category = categoryOf($this->workspace);
    $this->tag = tagOf($this->workspace, 'gift');
    $this->contact = contactOf($this->workspace, 'Jeweller');
    $this->ring = Transactions::expense($this->workspace, $this->secret, 7000, [
        'description' => 'Ring', 'lines' => [['category_id' => $this->category->id]], 'tag_ids' => [$this->tag->id], 'contact_id' => $this->contact->id,
    ], $this->member);
    $this->hide = fn (string $visibility, $account = null, $user = null) => ($this->client)($user ?? $this->member)->patchJson('/api/v1/accounts/'.($account ?? $this->secret)->id, ['visibility' => $visibility])->assertOk();
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('is there for the owner of its account only', function (string $who) {
    $other = $this->others[$who];
    $url = "/api/v1/transactions/{$this->ring->id}";
    $none = ($this->client)($other)->getJson('/api/v1/transactions/01jabcdefghjkmnpqrstvwxyz0')->assertStatus(404)->getContent();
    $client = ($this->client)($other);

    expect($client->getJson($url)->assertStatus(404)->assertContract()->getContent())->toBe($none)
        ->and($client->patchJson($url, ['description' => 'x'])->assertStatus(404)->getContent())->toBe($none)
        ->and($client->deleteJson($url)->assertStatus(404)->getContent())->toBe($none)
        ->and($client->postJson("{$url}/post")->assertStatus(404)->getContent())->toBe($none)
        ->and($client->postJson("{$url}/submit")->assertStatus(404)->getContent())->toBe($none)
        ->and($client->postJson("{$url}/void", ['reason' => 'x'])->assertStatus(404)->getContent())->toBe($none);

    foreach ([
        [], ['account_id' => $this->secret->id], ['category_id' => $this->category->id], ['tag_id' => $this->tag->id], ['contact_id' => $this->contact->id], ['search' => 'ring'],
        ['visibility' => 'private'], ['amount' => ['currency' => 'EGP', 'from' => 7000, 'to' => 7000]], ['status' => 'posted'], ['uncategorised' => 'false'],
    ] as $filter) {
        $client->getJson('/api/v1/transactions?'.http_build_query(['filter' => $filter]))->assertOk()->assertContract()
            ->assertJsonPath('data', [])->assertJsonPath('meta.totals.expense.amount', 0);
        ($this->client)($this->member)->getJson('/api/v1/transactions?'.http_build_query(['filter' => $filter]))->assertOk()->assertContract()
            ->assertJsonPath('data.0.id', $this->ring->id)->assertJsonPath('meta.totals.expense.amount', 7000);
        $client = ($this->client)($other);
    }

    // In a bulk change it is as unknown as an id that does not exist.
    $unknown = '01jabcdefghjkmnpqrstvwxyz0';
    $errors = $client->postJson('/api/v1/transactions/bulk', ['ids' => [$this->ring->id, $unknown], 'action' => 'add_tags', 'tag_ids' => [$this->tag->id]])
        ->assertApiError(422, 'bulk_refused')->assertContract()->json('error.details.errors');
    expect($errors[$this->ring->id])->toBe($errors[$unknown])->and($errors[$unknown]['code'])->toBe('not_found');
    if ($who !== 'member') {
        expect($client->getJson('/api/v1/activity')->assertOk()->getContent())->not->toContain($this->ring->id);
    }
    // Nor can they record in that account, and the answer is that of an account that is not there.
    $body = fn (string $account) => ['type' => 'expense', 'account_id' => $account, 'amount' => money(1)];
    $answer = $client->postJson('/api/v1/transactions', $body($unknown))->assertValidationFailed(['account_id'])->json('error');
    expect($client->postJson('/api/v1/transactions', $body($this->secret->id))->assertValidationFailed(['account_id'])->json('error'))->toBe($answer);
})->with(['owner', 'admin', 'member']);

it('belongs to its owner, whatever the role', function () {
    ($this->client)($this->member)->getJson("/api/v1/transactions/{$this->ring->id}")->assertOk()->assertContract()
        ->assertJsonPath('data.visibility', 'private')->assertJsonPath('data.owner_user_id', $this->member->id)
        ->assertJsonPath('data.can', ['update' => true, 'post' => false, 'submit' => false, 'void' => true, 'delete' => false]);
    ($this->client)($this->member)->patchJson("/api/v1/transactions/{$this->ring->id}", ['amount' => money(8000)])->assertOk();
    expect(logOf($this->workspace, $this->ring->id)->pluck('private_to')->unique()->values()->all())->toBe([$this->member->id]);
});

it('counts as use of a category, a tag, a contact and an account without saying whose', function () {
    $owner = ($this->client)($this->others['owner']);
    $owner->deleteJson("/api/v1/contacts/{$this->contact->id}")->assertApiError(409, 'contact_in_use');
    $message = $owner->deleteJson("/api/v1/categories/{$this->category->id}")->assertStatus(409);
    expect($message->getContent())->not->toContain($this->ring->id)->not->toContain('Ring');
    ($this->client)($this->member)->deleteJson("/api/v1/accounts/{$this->secret->id}")->assertApiError(409, 'account_in_use');
});

it('refuses another visibility than that of the account, in one place', function () {
    $body = fn ($account, string $visibility) => ['type' => 'expense', 'account_id' => $account->id, 'amount' => money(1), 'visibility' => $visibility];
    $client = ($this->client)($this->member);
    $client->postJson('/api/v1/transactions', $body($this->shared, 'private'))->assertApiError(422, 'visibility_follows_account')->assertContract();
    $client->postJson('/api/v1/transactions', $body($this->secret, 'workspace'))->assertApiError(422, 'visibility_follows_account')->assertContract();
    $client->postJson('/api/v1/transactions', $body($this->secret, 'private'))->assertCreated()->assertContract()->assertJsonPath('data.visibility', 'private')->assertJsonPath('data.owner_user_id', $this->member->id);
    $client->patchJson("/api/v1/transactions/{$this->ring->id}", ['visibility' => 'workspace'])->assertApiError(422, 'visibility_follows_account')->assertContract();
    $client->patchJson("/api/v1/transactions/{$this->ring->id}", ['visibility' => 'private'])->assertOk();
    $client->postJson('/api/v1/transactions/transfer', ['from_account_id' => $this->secret->id, 'to_account_id' => $this->shared->id, 'amount' => money(1), 'visibility' => 'private'])->assertApiError(422, 'visibility_follows_account')->assertContract();
});

it('follows its account when that is hidden, whoever recorded it, and comes back when it is shared', function () {
    ($this->hide)('workspace');
    ($this->client)($this->others['owner'])->getJson("/api/v1/transactions/{$this->ring->id}")->assertOk()->assertJsonPath('data.visibility', 'workspace')->assertJsonPath('data.owner_user_id', null);
    $theirs = Transactions::expense($this->workspace, $this->secret, 500, as: $this->others['member']);
    $draft = Transactions::expense($this->workspace, $this->secret, 500, ['status' => 'draft'], $this->others['member']);
    $deleted = Transactions::expense($this->workspace, $this->secret, 500, ['status' => 'draft'], $this->others['member']);
    ($this->client)($this->others['member'])->deleteJson("/api/v1/transactions/{$deleted->id}")->assertNoContent();

    ($this->hide)('private');
    foreach ([$theirs, $draft] as $row) {
        ($this->client)($this->others['member'])->getJson("/api/v1/transactions/{$row->id}")->assertStatus(404);
        ($this->client)($this->member)->getJson("/api/v1/transactions/{$row->id}")->assertOk()->assertContract()->assertJsonPath('data.owner_user_id', $this->member->id)
            ->assertJsonPath('data.can.update', true)->assertJsonPath('data.created_by.id', $this->others['member']->id);
    }
    ($this->client)($this->others['owner'])->getJson('/api/v1/transactions')->assertJsonPath('data', [])->assertJsonPath('meta.totals.expense.amount', 0);
    expect(Tenants::within($this->workspace, fn () => Transaction::query()->withTrashed()->where('account_id', $this->secret->id)->pluck('visibility')->unique()->all()))->toBe(['private']);
});

it('lets only who recorded it move a shared transaction to a private account', function () {
    $theirs = Transactions::expense($this->workspace, $this->shared, 500, as: $this->others['member']);
    $admin = $this->others['admin'];
    $mine = Accounts::make($this->workspace, ['visibility' => 'private'], as: $admin);
    // It would be gone for the member who recorded it.
    ($this->client)($admin)->patchJson("/api/v1/transactions/{$theirs->id}", ['account_id' => $mine->id])->assertApiError(403, 'forbidden')->assertContract();

    $own = Transactions::expense($this->workspace, $this->shared, 500, ['description' => 'Flowers'], $admin);
    ($this->client)($admin)->patchJson("/api/v1/transactions/{$own->id}", ['account_id' => $mine->id, 'description' => 'Earrings'])->assertOk()->assertContract()->assertJsonPath('data.visibility', 'private');
    ($this->client)($this->others['owner'])->getJson("/api/v1/transactions/{$own->id}")->assertStatus(404);
    // The others read that it is gone, and not where to or what it is called now.
    $log = ($this->client)($this->others['owner'])->getJson('/api/v1/activity')->assertOk()->getContent();
    expect($log)->not->toContain('Earrings')->not->toContain($mine->id);
    ($this->client)($admin)->patchJson("/api/v1/transactions/{$own->id}", ['account_id' => $this->shared->id])->assertOk()->assertJsonPath('data.visibility', 'workspace');
    $log = ($this->client)($this->others['owner'])->getJson('/api/v1/activity')->assertOk()->getContent();
    expect($log)->not->toContain($mine->id);
});

it('keeps a hidden side out of what everybody reads, also when the account is hidden later', function () {
    [$out, $in] = Transactions::transfer($this->workspace, $this->shared, $this->secret, 400, as: $this->member);
    $owner = $this->others['owner'];
    ($this->client)($owner)->getJson("/api/v1/transactions/{$out->id}")->assertOk()->assertJsonPath('data.counterpart.is_hidden', true)->assertJsonPath('data.can.void', false);
    ($this->hide)('workspace');
    ($this->client)($owner)->getJson("/api/v1/transactions/{$out->id}")->assertJsonPath('data.counterpart.account.name', 'Secret savings')->assertJsonPath('data.can.void', true);
    ($this->hide)('private');
    $list = ($this->client)($owner)->getJson('/api/v1/transactions')->assertOk()->assertContract();
    expect($list->json('data.*.id'))->toBe([$out->id])->and($list->getContent())->not->toContain($in->id)->not->toContain('Secret');
    $bulk = ($this->client)($owner)->postJson('/api/v1/transactions/bulk', ['ids' => [$out->id], 'action' => 'void', 'reason' => 'x'])->assertApiError(422, 'bulk_refused')->assertContract();
    expect($bulk->json("error.details.errors.{$out->id}.code"))->toBe('forbidden');
});

it('writes nothing about it where others read', function () {
    $actions = Tenants::within($this->workspace, fn () => ActivityLog::query()->whereNull('private_to')->pluck('subject_id')->all());
    expect($actions)->not->toContain($this->ring->id)->not->toContain($this->secret->id);
});
