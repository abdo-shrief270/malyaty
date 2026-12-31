<?php

use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\PrivateAccountCount;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;

// $this->member has a private account. The owner of the workspace, an admin and another member are everybody else.
beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->owner = $this->workspace->owner;
    $this->member = Tenants::member($this->workspace);
    $this->others = ['owner' => $this->owner, 'admin' => Tenants::member($this->workspace, Role::ADMIN), 'member' => Tenants::member($this->workspace)];
    $this->client = fn ($user) => Tenants::as($this, $user, $this->workspace);
    $this->private = Accounts::make($this->workspace, ['name' => 'Secret savings', 'visibility' => 'private'], 900000, $this->member);
    $this->shared = Accounts::make($this->workspace, ['name' => 'House'], 1000);
});

it('is there for its owner only', function (string $who) {
    $other = $this->others[$who];
    $url = "/api/v1/accounts/{$this->private->id}";

    foreach (['', 'filter[visibility]=private', 'filter[currency]=EGP'] as $query) {
        $list = ($this->client)($other)->getJson('/api/v1/accounts?'.$query)->assertOk()->assertContract();
        expect($list->getContent())->not->toContain($this->private->id)->not->toContain('Secret')
            ->and($list->json('meta.totals.assets.amount'))->toBe($query === 'filter[visibility]=private' ? 0 : 1000);
    }
    // Not even "forbidden", which would say that it exists.
    $none = ($this->client)($other)->getJson('/api/v1/accounts/01jabcdefghjkmnpqrstvwxyz0')->assertStatus(404)->getContent();
    expect(($this->client)($other)->getJson($url)->assertStatus(404)->assertContract()->getContent())->toBe($none)
        ->and(($this->client)($other)->patchJson($url, ['name' => 'X'])->assertStatus(404)->getContent())->toBe($none)
        ->and(($this->client)($other)->patchJson($url, ['visibility' => 'workspace'])->assertStatus(404)->getContent())->toBe($none)
        ->and(($this->client)($other)->postJson($url.'/archive')->assertStatus(404)->getContent())->toBe($none)
        ->and(($this->client)($other)->deleteJson($url)->assertStatus(404)->getContent())->toBe($none);

    $mine = ($this->client)($this->member)->getJson('/api/v1/accounts')->assertOk()->assertContract()->assertJsonPath('meta.totals.assets.amount', 901000);
    expect($mine->json('data.*.id'))->toEqualCanonicalizing([$this->private->id, $this->shared->id]);
    ($this->client)($this->member)->getJson($url)->assertOk()->assertContract()
        ->assertJsonPath('data.name', 'Secret savings')->assertJsonPath('data.owner_user_id', $this->member->id)
        ->assertJsonPath('data.can', ['update' => true, 'delete' => true, 'archive' => true, 'change_visibility' => true, 'reconcile' => true]);
})->with(['owner', 'admin', 'member']);

it('leaves no trace of itself in the position of a new account or the activity log', function () {
    // The shared account was made after the private one and does not come after it.
    expect($this->shared->sort)->toBe(1);

    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$this->private->id}", ['name' => 'Ring', 'sort' => 7])->assertOk();
    ($this->client)($this->member)->postJson("/api/v1/accounts/{$this->private->id}/archive")->assertOk();
    ($this->client)($this->member)->deleteJson("/api/v1/accounts/{$this->private->id}")->assertNoContent();

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $this->private->id)->get());
    expect($log)->toHaveCount(4)->and($log->pluck('private_to')->unique()->all())->toBe([$this->member->id]);
    expect(($this->client)($this->owner)->getJson('/api/v1/activity')->assertOk()->getContent())->not->toContain($this->private->id);
});

it('does not show how many there are in the position of what their owner shares', function () {
    foreach (['One', 'Two', 'Three'] as $name) {
        $last = Accounts::make($this->workspace, ['name' => $name, 'visibility' => 'private'], as: $this->member);
    }
    expect($last->sort)->toBeGreaterThan(3);

    $shared = Accounts::make($this->workspace, ['name' => 'Joint'], as: $this->member);
    expect($shared->sort)->toBe(2);

    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$last->id}", ['visibility' => 'workspace'])->assertOk()->assertJsonPath('data.sort', 3);
    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$this->private->id}", ['visibility' => 'workspace', 'sort' => 1])->assertOk()->assertJsonPath('data.sort', 1);
});

it('is made private by who created it only', function () {
    $made = Accounts::make($this->workspace, ['name' => 'Joint'], as: $this->member);
    $hide = fn ($user) => ($this->client)($user)->patchJson("/api/v1/accounts/{$made->id}", ['visibility' => 'private']);

    $hide($this->owner)->assertApiError(403, 'forbidden')->assertContract();
    $hide($this->others['admin'])->assertApiError(403, 'forbidden');
    // What it is already is no change.
    ($this->client)($this->owner)->patchJson("/api/v1/accounts/{$made->id}", ['visibility' => 'workspace', 'name' => 'Ours'])->assertOk();

    $hide($this->member)->assertOk()->assertContract()->assertJsonPath('data.visibility', 'private')->assertJsonPath('data.owner_user_id', $this->member->id);
    ($this->client)($this->owner)->getJson("/api/v1/accounts/{$made->id}")->assertApiError(404, 'not_found');
    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$made->id}", ['visibility' => 'workspace'])->assertOk()->assertContract()
        ->assertJsonPath('data.visibility', 'workspace')->assertJsonPath('data.owner_user_id', null);
    ($this->client)($this->owner)->getJson("/api/v1/accounts/{$made->id}")->assertOk();
});

it('is not made private by somebody who may not change it any more', function () {
    $made = Accounts::make($this->workspace, as: $this->member);
    $role = Tenants::role($this->workspace, 'Adds only', ['accounts.view', 'accounts.create']);
    Tenants::within($this->workspace, fn () => WorkspaceMember::query()->where('user_id', $this->member->id)->update(['role_id' => $role->id]));

    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$made->id}", ['visibility' => 'private'])->assertApiError(403, 'forbidden');
    ($this->client)($this->member)->getJson("/api/v1/accounts/{$made->id}")->assertJsonPath('data.can.change_visibility', false);
});

it('tells the log nothing that was private when it is shared or hidden together with other changes', function () {
    $made = Accounts::make($this->workspace, ['name' => 'Joint'], as: $this->member);
    $patch = fn (array $data) => ($this->client)($this->member)->patchJson("/api/v1/accounts/{$made->id}", $data)->assertOk();

    $patch(['visibility' => 'private', 'name' => 'Engagement ring']);
    $patch(['visibility' => 'workspace', 'name' => 'Holiday']);

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('subject_id', $made->id)->orderBy('id')->get());
    expect($log->map(fn ($entry) => [$entry->action, $entry->private_to])->all())->toBe([
        ['account.created', null],
        ['account.visibility_changed', $this->member->id],
        ['account.updated', $this->member->id],
        ['account.updated', $this->member->id],
        ['account.visibility_changed', null],
    ]);
    expect(($this->client)($this->owner)->getJson('/api/v1/activity')->assertOk()->getContent())->not->toContain('Engagement');
});

it('raises an event inside the transaction, so that what follows the account can veto it', function () {
    $made = Accounts::make($this->workspace, as: $this->member);
    $seen = [];
    Event::listen(AccountVisibilityChanged::class, function (AccountVisibilityChanged $event) use (&$seen) {
        $seen[] = [$event->account->id, $event->account->visibility, $event->account->owner_user_id, $event->account->isDirty()];
    });
    $patch = fn (array $data) => ($this->client)($this->member)->patchJson("/api/v1/accounts/{$made->id}", $data);
    $patch(['name' => 'X', 'visibility' => 'workspace'])->assertOk();
    $patch(['visibility' => 'private'])->assertOk();
    $patch(['visibility' => 'workspace'])->assertOk();
    expect($seen)->toBe([[$made->id, 'private', $this->member->id, false], [$made->id, 'workspace', null, false]]);

    Event::listen(AccountVisibilityChanged::class, fn () => throw new RuntimeException('no'));
    $patch(['visibility' => 'private'])->assertStatus(500);
    expect(Tenants::within($this->workspace, fn () => Account::query()->findOrFail($made->id))->visibility)->toBe('workspace');
});

it('is read again as the acting member when it is changed', function () {
    $stale = Accounts::make($this->workspace, as: $this->member);
    ($this->client)($this->member)->patchJson("/api/v1/accounts/{$stale->id}", ['visibility' => 'private'])->assertOk();

    // The admin loaded it a moment before it became private.
    expect(fn () => Tenants::within($this->workspace, fn () => app(UpdateAccount::class)->handle($stale, ['name' => 'X']), as: $this->others['admin']))
        ->toThrow(ModelNotFoundException::class);
});

it('counts the private accounts of each member and says nothing else', function () {
    Accounts::make($this->workspace, ['visibility' => 'private'], as: $this->member);
    Accounts::make($this->workspace, ['visibility' => 'private']);
    $gone = Accounts::make($this->workspace, ['visibility' => 'private']);
    ($this->client)($this->owner)->deleteJson("/api/v1/accounts/{$gone->id}")->assertNoContent();
    Accounts::make(Tenants::workspace($this->member), ['visibility' => 'private']);

    expect(Tenants::within($this->workspace, fn () => app(PrivateAccountCount::class)->byMember(), as: $this->owner))
        ->toEqualCanonicalizing([$this->member->id => 2, $this->owner->id => 1]);
});
