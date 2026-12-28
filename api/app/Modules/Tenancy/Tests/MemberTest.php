<?php

require_once __DIR__.'/Helpers.php';

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Notifications\WorkspaceInvitation;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/** Invites the address as the owner and returns the token from the email. */
function inviteInto(Workspace $workspace, string $email, string $role = Role::MEMBER): string
{
    Notification::fake();
    Tenants::as(testCase(), $workspace->owner, $workspace)
        ->postJson('/api/v1/members/invite', ['email' => $email, 'role_id' => Role::system($role)->id])
        ->assertCreated();

    $token = null;
    Notification::assertSentOnDemand(WorkspaceInvitation::class, function (WorkspaceInvitation $mail, array $channels, AnonymousNotifiable $to) use (&$token, $email) {
        if ($to->routes['mail'] !== mb_strtolower($email)) {
            return false;
        }
        $token = substr($mail->url, strrpos($mail->url, '/') + 1);

        return true;
    });

    return (string) $token;
}

it('invites an email address and sends the link in the workspace language', function (string $locale, string $link) {
    Notification::fake();
    config(['product.web_url' => 'https://app.example.test']);
    $workspace = Tenants::workspace(User::factory()->create(['name' => 'Mona']), ['name' => 'Studio', 'locale' => $locale]);

    $response = Tenants::as($this, $workspace->owner, $workspace)
        ->postJson('/api/v1/members/invite', ['email' => 'Omar@Example.com', 'role_id' => Role::system(Role::ADMIN)->id])
        ->assertCreated()->assertContract();

    $response->assertJsonPath('data.user', null)
        ->assertJsonPath('data.invited_email', 'omar@example.com')
        ->assertJsonPath('data.status', 'invited')
        ->assertJsonPath('data.role.key', 'admin')
        ->assertJsonPath('data.is_me', false);
    expect($response->json('data'))->not->toHaveKey('invite_token');

    Notification::assertSentOnDemand(WorkspaceInvitation::class, function (WorkspaceInvitation $mail, array $channels, AnonymousNotifiable $to) use ($locale, $link) {
        $member = Tenants::within(Workspace::query()->sole(), fn () => WorkspaceMember::query()->where('status', 'invited')->sole());
        $token = substr($mail->url, strlen($link));

        return $to->routes['mail'] === 'omar@example.com'
            && str_starts_with($mail->url, $link)
            && $mail->locale === $locale
            && $mail->workspaceName === 'Studio' && $mail->inviterName === 'Mona'
            // Only the hash of the token is stored.
            && $member->invite_token === hash('sha256', $token) && $member->invite_token !== $token;
    });

    $log = Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'member.invited')->sole());
    expect($log->changes)->toEqual(['invited_email' => 'omar@example.com', 'role' => 'admin'])
        ->and(json_encode($log->changes))->not->toContain('token');
})->with([
    ['ar', 'https://app.example.test/invites/'],
    ['en', 'https://app.example.test/en/invites/'],
]);

it('writes the invitation email in Arabic and English', function (string $locale, string $subject) {
    config(['app.name' => 'Wallet']);

    Notification::route('mail', 'omar@example.com')
        ->notifyNow((new WorkspaceInvitation('https://app.example.test/invites/abc', 'Studio', 'Mona'))->locale($locale));

    $email = app('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
    expect($email->getSubject())->toBe($subject)
        ->and((string) $email->getHtmlBody())->toContain('https://app.example.test/invites/abc')->toContain('Wallet')->toContain('Studio');
})->with([
    ['en', 'Mona invited you to Studio'],
    ['ar', 'Mona يدعوك إلى Studio'],
]);

it('sends a new link for an address that is already invited, and ends the old one', function () {
    $workspace = Tenants::workspace();
    $first = inviteInto($workspace, 'omar@example.com', Role::VIEWER);
    $second = inviteInto($workspace, 'OMAR@example.com', Role::ADMIN);

    expect($second)->not->toBe($first);
    Tenants::within($workspace, function () {
        expect(WorkspaceMember::query()->where('status', 'invited')->sole()->role->key)->toBe('admin');
    });
    $this->getJson("/api/v1/invites/{$first}")->assertApiError(404, 'not_found');
    $this->getJson("/api/v1/invites/{$second}")->assertOk();
});

it('refuses an invitation that cannot work', function () {
    Notification::fake();
    $workspace = Tenants::workspace();
    $member = Tenants::member($workspace);
    $other = Tenants::workspace();
    $foreignRole = Tenants::role($other, 'Theirs', ['tenancy.view']);
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->postJson('/api/v1/members/invite', [])->assertValidationFailed(['email', 'role_id'])->assertContract();
    $client->postJson('/api/v1/members/invite', ['email' => 'nope', 'role_id' => Role::system(Role::MEMBER)->id])->assertValidationFailed(['email']);
    // A role of another workspace does not exist here.
    $client->postJson('/api/v1/members/invite', ['email' => 'a@example.com', 'role_id' => $foreignRole->id])->assertValidationFailed(['role_id'])->assertContract();
    $client->postJson('/api/v1/members/invite', ['email' => 'a@example.com', 'role_id' => Role::system(Role::OWNER)->id])
        ->assertApiError(422, 'role_not_assignable')->assertContract();
    $client->postJson('/api/v1/members/invite', ['email' => strtoupper($member->email), 'role_id' => Role::system(Role::MEMBER)->id])
        ->assertApiError(409, 'already_member')->assertContract();

    Notification::assertNothingSent();
});

it('counts members and open invitations against the plan', function () {
    Notification::fake();
    $this->app->bind(Quota::class, fn () => new class implements Quota
    {
        public function consume(string $metric, int $amount = 1): void {}

        public function release(string $metric, int $amount = 1): void {}

        public function ensureRoom(string $metric, int $current, int $adding = 1): void
        {
            if ($metric === 'members' && $current + $adding > 2) {
                throw ApiException::quotaExceeded($metric, null);
            }
        }
    });
    $workspace = Tenants::workspace();
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $role = Role::system(Role::MEMBER)->id;

    $client->postJson('/api/v1/members/invite', ['email' => 'one@example.com', 'role_id' => $role])->assertCreated();
    $response = $client->postJson('/api/v1/members/invite', ['email' => 'two@example.com', 'role_id' => $role])
        ->assertApiError(429, 'quota_exceeded')->assertContract();
    expect($response->json('error.details.metric'))->toBe('members');
    // Sending the open invitation again takes no new seat.
    $client->postJson('/api/v1/members/invite', ['email' => 'one@example.com', 'role_id' => $role])->assertCreated();
});

it('lets only those who manage the workspace invite', function (string $role) {
    Notification::fake();
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, $role);

    Tenants::as($this, $user, $workspace)
        ->postJson('/api/v1/members/invite', ['email' => 'a@example.com', 'role_id' => Role::system(Role::VIEWER)->id])
        ->assertApiError(403, 'forbidden')->assertContract();

    Notification::assertNothingSent();
})->with([Role::MEMBER, Role::VIEWER]);

it('shows what an invitation is for before sign-in', function () {
    $workspace = Tenants::workspace(User::factory()->create(['name' => 'Mona']), ['name' => 'Studio', 'type' => 'business']);
    $token = inviteInto($workspace, 'omar@example.com', Role::VIEWER);

    asGuest()->getJson("/api/v1/invites/{$token}")->assertOk()->assertContract()->assertExactJson(['data' => [
        'workspace' => ['name' => 'Studio', 'type' => 'business'],
        'invited_email' => 'omar@example.com',
        'invited_by' => 'Mona',
        'role' => ['id' => Role::system(Role::VIEWER)->id, 'key' => 'viewer', 'name' => 'Viewer', 'is_system' => true],
        'expires_at' => Tenants::within($workspace, fn () => WorkspaceMember::query()->where('status', 'invited')->sole())->invite_expires_at->toIso8601ZuluString(),
    ]]);
    $this->getJson('/api/v1/invites/not-a-token')->assertApiError(404, 'not_found')->assertContract();
});

it('lets the invited person join', function () {
    $workspace = Tenants::workspace(null, ['name' => 'Studio']);
    $token = inviteInto($workspace, 'omar@example.com', Role::ADMIN);
    $omar = User::factory()->create(['email' => 'omar@example.com']);

    $this->actingAs($omar, 'sanctum')->postJson("/api/v1/invites/{$token}/accept")
        ->assertOk()->assertContract()
        ->assertJsonPath('data.id', $workspace->id)->assertJsonPath('data.role.key', 'admin');

    Tenants::within($workspace, function () use ($omar) {
        $member = WorkspaceMember::query()->where('user_id', $omar->id)->sole();
        expect($member->status)->toBe('active')->and($member->invite_token)->toBeNull()->and($member->joined_at)->not->toBeNull();
        expect(ActivityLog::query()->where('action', 'member.joined')->sole()->user_id)->toBe($omar->id);
    });
    $this->getJson('/api/v1/me/workspaces')->assertJsonPath('data.0.id', $workspace->id);
    Tenants::as($this, $omar, $workspace)->getJson('/api/v1/members')->assertOk();

    // A link works once.
    $this->postJson("/api/v1/invites/{$token}/accept")->assertApiError(422, 'invite_invalid')->assertContract();
});

it('does not let somebody in who registered with the invited address without owning it', function () {
    $workspace = Tenants::workspace();
    $token = inviteInto($workspace, 'cfo@example.com', Role::ADMIN);
    // Whoever holds a forwarded link can register with the address. They cannot confirm it.
    $impostor = User::factory()->unverified()->create(['email' => 'cfo@example.com']);

    $this->actingAs($impostor, 'sanctum')->postJson("/api/v1/invites/{$token}/accept")
        ->assertApiError(403, 'email_not_verified')->assertContract();

    expect($impostor->refresh()->hasVerifiedEmail())->toBeFalse();
    Tenants::within($workspace, fn () => expect(WorkspaceMember::query()->where('user_id', $impostor->id)->exists())->toBeFalse());
    Tenants::as($this, $impostor, $workspace)->getJson('/api/v1/members')->assertApiError(403, 'workspace_forbidden');

    // Once the mailbox is proved, the same link works.
    $impostor->forceFill(['email_verified_at' => now()])->save();
    $this->actingAs($impostor, 'sanctum')->postJson("/api/v1/invites/{$token}/accept")->assertOk();
});

it('does not let somebody else use a forwarded link', function () {
    $workspace = Tenants::workspace();
    $token = inviteInto($workspace, 'omar@example.com');
    $stranger = User::factory()->create(['email' => 'stranger@example.com']);

    $this->actingAs($stranger, 'sanctum')->postJson("/api/v1/invites/{$token}/accept")
        ->assertApiError(403, 'invite_email_mismatch')->assertContract();

    $this->getJson('/api/v1/me/workspaces')->assertJsonCount(0, 'data');
    Tenants::as($this, $stranger, $workspace)->getJson('/api/v1/members')->assertApiError(403, 'workspace_forbidden');
});

it('refuses an invitation that expired, was withdrawn, or whose workspace is closed', function () {
    $omar = User::factory()->create(['email' => 'omar@example.com']);

    $expired = Tenants::workspace();
    $token = inviteInto($expired, 'omar@example.com');
    $this->travel(8)->days();
    $this->actingAs($omar, 'sanctum')->postJson("/api/v1/invites/{$token}/accept")->assertApiError(422, 'invite_invalid');
    $this->getJson("/api/v1/invites/{$token}")->assertApiError(404, 'not_found');
    $this->travelBack();

    $withdrawn = Tenants::workspace();
    $token = inviteInto($withdrawn, 'omar@example.com');
    $invitation = Tenants::within($withdrawn, fn () => WorkspaceMember::query()->where('status', 'invited')->sole());
    Tenants::as($this, $withdrawn->owner, $withdrawn)->deleteJson("/api/v1/members/{$invitation->id}")->assertNoContent()->assertContract();
    $this->actingAs($omar, 'sanctum')->postJson("/api/v1/invites/{$token}/accept")->assertApiError(422, 'invite_invalid');

    $closed = Tenants::workspace();
    $token = inviteInto($closed, 'omar@example.com');
    $closed->delete();
    $this->actingAs($omar, 'sanctum')->postJson("/api/v1/invites/{$token}/accept")->assertApiError(422, 'invite_invalid');
});

it('lists members and open invitations of this workspace only', function () {
    $workspace = Tenants::workspace(User::factory()->create(['name' => 'Owner']));
    $viewer = Tenants::member($workspace, Role::VIEWER, User::factory()->create(['name' => 'Viewer']));
    inviteInto($workspace, 'invited@example.com');
    $other = Tenants::workspace(User::factory()->create(['name' => 'Elsewhere']));
    inviteInto($other, 'elsewhere@example.com');

    $response = Tenants::as($this, $viewer, $workspace)->getJson('/api/v1/members')->assertOk()->assertContract();

    expect($response->json('data'))->toHaveCount(3)
        ->and(collect($response->json('data'))->pluck('user.name')->filter()->sort()->values()->all())->toBe(['Owner', 'Viewer'])
        ->and(collect($response->json('data'))->firstWhere('is_me', true)['user']['id'])->toBe($viewer->id)
        ->and($response->json('meta.next_cursor'))->toBeNull();
    expect($this->getJson('/api/v1/members?filter[status]=invited')->assertOk()->json('data.*.invited_email'))->toBe(['invited@example.com']);

    $page = $this->getJson('/api/v1/members?limit=2')->assertOk()->assertContract();
    expect($page->json('data'))->toHaveCount(2)->and($page->json('meta.next_cursor'))->toBeString();
    expect($this->getJson('/api/v1/members?limit=2&cursor='.$page->json('meta.next_cursor'))->json('data'))->toHaveCount(1);
});

it('filters members by status and refuses a status that is none', function () {
    $workspace = Tenants::workspace();
    inviteInto($workspace, 'omar@example.com');
    $client = Tenants::as($this, $workspace->owner, $workspace);

    expect($client->getJson('/api/v1/members?filter[status]=invited')->assertOk()->assertContract()->json('data.*.invited_email'))->toBe(['omar@example.com'])
        ->and($client->getJson('/api/v1/members?filter[status]=active')->json('data.*.user.id'))->toBe([$workspace->owner_id]);
    $client->getJson('/api/v1/members?filter[status]=gone')->assertValidationFailed(['filter.status'])->assertContract();
    $client->getJson('/api/v1/members?filter[status][]=active')->assertValidationFailed(['filter.status']);
});

it('cannot see, change or remove a member of another workspace', function () {
    $workspace = Tenants::workspace();
    $other = Tenants::workspace();
    $theirs = Tenants::member($other);
    $theirMember = Tenants::within($other, fn () => WorkspaceMember::query()->where('user_id', $theirs->id)->sole());
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->getJson("/api/v1/members/{$theirMember->id}")->assertApiError(404, 'not_found')->assertContract();
    $client->patchJson("/api/v1/members/{$theirMember->id}", ['status' => 'suspended'])->assertApiError(404, 'not_found')->assertContract();
    $client->deleteJson("/api/v1/members/{$theirMember->id}")->assertApiError(404, 'not_found')->assertContract();

    expect(Tenants::within($other, fn () => WorkspaceMember::query()->find($theirMember->id))->status)->toBe('active');
});

it('changes a member\'s role, suspends and restores them', function () {
    $workspace = Tenants::workspace();
    $user = Tenants::member($workspace, Role::MEMBER);
    $member = Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $user->id)->sole());
    $custom = Tenants::role($workspace, 'Bookkeeper', ['tenancy.view']);
    $client = Tenants::as($this, $workspace->owner, $workspace);

    $client->getJson("/api/v1/members/{$member->id}")->assertOk()->assertContract()->assertJsonPath('data.role.key', 'member');
    $client->patchJson("/api/v1/members/{$member->id}", ['role_id' => $custom->id])
        ->assertOk()->assertContract()->assertJsonPath('data.role.key', 'bookkeeper')->assertJsonPath('data.role.is_system', false);
    $client->patchJson("/api/v1/members/{$member->id}", ['status' => 'suspended'])->assertOk()->assertJsonPath('data.status', 'suspended');

    Tenants::as($this, $user, $workspace)->getJson('/api/v1/members')->assertApiError(403, 'workspace_forbidden');

    Tenants::as($this, $workspace->owner, $workspace)->patchJson("/api/v1/members/{$member->id}", ['status' => 'active'])->assertOk();
    Tenants::as($this, $user, $workspace)->getJson('/api/v1/members')->assertOk();

    $actions = Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'member.updated')->orderBy('id')->get());
    expect($actions)->toHaveCount(3)->and($actions[0]->changes['role'])->toEqual(['old' => 'member', 'new' => 'bookkeeper']);
});

it('refuses changes that would break the workspace', function () {
    $workspace = Tenants::workspace();
    $admin = Tenants::member($workspace, Role::ADMIN);
    $token = inviteInto($workspace, 'invited@example.com');
    [$ownerRow, $adminRow, $invitation] = Tenants::within($workspace, fn () => [
        WorkspaceMember::query()->where('user_id', $workspace->owner_id)->sole(),
        WorkspaceMember::query()->where('user_id', $admin->id)->sole(),
        WorkspaceMember::query()->where('status', 'invited')->sole(),
    ]);
    $client = Tenants::as($this, $admin, $workspace);

    $client->patchJson("/api/v1/members/{$adminRow->id}", ['role_id' => Role::system(Role::VIEWER)->id])->assertApiError(422, 'cannot_change_self')->assertContract();
    $client->patchJson("/api/v1/members/{$ownerRow->id}", ['status' => 'suspended'])->assertApiError(422, 'owner_is_fixed')->assertContract();
    $client->deleteJson("/api/v1/members/{$ownerRow->id}")->assertApiError(422, 'owner_is_fixed')->assertContract();
    $client->patchJson("/api/v1/members/{$invitation->id}", ['status' => 'active'])->assertApiError(422, 'invitation_pending')->assertContract();
    $client->patchJson("/api/v1/members/{$adminRow->id}", ['status' => 'gone'])->assertValidationFailed(['status'])->assertContract();
    $client->patchJson("/api/v1/members/{$invitation->id}", ['role_id' => '01jabcdefghjkmnpqrstvwxyz0'])->assertValidationFailed(['role_id']);
    // An admin cannot make anybody the owner, themself included.
    $member = Tenants::member($workspace);
    $memberRow = Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $member->id)->sole());
    $client->patchJson("/api/v1/members/{$memberRow->id}", ['role_id' => Role::system(Role::OWNER)->id])->assertApiError(403, 'forbidden')->assertContract();

    // The owner cannot leave, and cannot hand over to an invitation.
    $owner = Tenants::as($this, $workspace->owner, $workspace);
    $owner->deleteJson("/api/v1/members/{$ownerRow->id}")->assertApiError(422, 'owner_is_fixed');
    $owner->patchJson("/api/v1/members/{$invitation->id}", ['role_id' => Role::system(Role::OWNER)->id])->assertApiError(422, 'owner_must_be_active')->assertContract();
    expect($token)->not->toBe('');
});

it('lets only those who manage the workspace change or remove members', function () {
    $workspace = Tenants::workspace();
    $member = Tenants::member($workspace, Role::MEMBER);
    $viewer = Tenants::member($workspace, Role::VIEWER);
    $viewerRow = Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $viewer->id)->sole());
    $client = Tenants::as($this, $member, $workspace);

    $client->patchJson("/api/v1/members/{$viewerRow->id}", ['role_id' => Role::system(Role::ADMIN)->id])->assertApiError(403, 'forbidden')->assertContract();
    $client->deleteJson("/api/v1/members/{$viewerRow->id}")->assertApiError(403, 'forbidden')->assertContract();

    expect(Tenants::within($workspace, fn () => WorkspaceMember::query()->find($viewerRow->id))->role->key)->toBe('viewer');
});

it('removes a member, and lets a member leave', function () {
    $workspace = Tenants::workspace();
    $removed = Tenants::member($workspace);
    $leaver = Tenants::member($workspace, Role::VIEWER);
    [$removedRow, $leaverRow] = Tenants::within($workspace, fn () => [
        WorkspaceMember::query()->where('user_id', $removed->id)->sole(),
        WorkspaceMember::query()->where('user_id', $leaver->id)->sole(),
    ]);

    Tenants::as($this, $workspace->owner, $workspace)->deleteJson("/api/v1/members/{$removedRow->id}")->assertNoContent()->assertContract();
    Tenants::as($this, $removed, $workspace)->getJson('/api/v1/members')->assertApiError(403, 'workspace_forbidden');

    // Leaving needs no permission.
    Tenants::as($this, $leaver, $workspace)->deleteJson("/api/v1/members/{$leaverRow->id}")->assertNoContent();
    $this->getJson('/api/v1/me/workspaces')->assertJsonCount(0, 'data');

    $log = Tenants::within($workspace, fn () => ActivityLog::query()->where('action', 'member.removed')->orderBy('id')->get());
    expect($log)->toHaveCount(2)->and($log[1]->user_id)->toBe($leaver->id)->and($log[0]->changes['role'])->toBe('member');
});

it('hands the workspace over to another member', function () {
    $workspace = Tenants::workspace();
    $previous = $workspace->owner;
    $next = Tenants::member($workspace, Role::MEMBER);
    $nextRow = Tenants::within($workspace, fn () => WorkspaceMember::query()->where('user_id', $next->id)->sole());

    Tenants::as($this, $previous, $workspace)->patchJson("/api/v1/members/{$nextRow->id}", ['role_id' => Role::system(Role::OWNER)->id])
        ->assertOk()->assertContract()->assertJsonPath('data.role.key', 'owner');

    expect($workspace->refresh()->owner_id)->toBe($next->id);
    Tenants::within($workspace, function () use ($previous, $next) {
        expect(WorkspaceMember::query()->where('user_id', $previous->id)->sole()->role->key)->toBe('admin')
            ->and(WorkspaceMember::query()->whereHas('role', fn ($query) => $query->where('key', 'owner'))->sole()->user_id)->toBe($next->id)
            ->and(ActivityLog::query()->where('action', 'workspace.ownership_transferred')->sole()->changes['owner_id'])->toEqual(['old' => $previous->id, 'new' => $next->id]);
    });
    // The previous owner can no longer close the workspace; the new one can.
    Tenants::as($this, $previous, $workspace)->deleteJson("/api/v1/workspaces/{$workspace->id}")->assertApiError(403, 'forbidden');
    Tenants::as($this, $next, $workspace)->deleteJson("/api/v1/workspaces/{$workspace->id}")->assertNoContent();
});

it('sends only so many invitations an hour', function () {
    Notification::fake();
    $workspace = Tenants::workspace();
    $role = Tenants::within($workspace, fn () => Role::system(Role::MEMBER)->id);

    foreach (range(1, 20) as $ignored) {
        Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/members/invite', ['email' => 'omar@example.com', 'role_id' => $role])->assertCreated();
    }

    Tenants::as($this, $workspace->owner, $workspace)->postJson('/api/v1/members/invite', ['email' => 'omar@example.com', 'role_id' => $role])
        ->assertStatus(429)->assertContract();
});
