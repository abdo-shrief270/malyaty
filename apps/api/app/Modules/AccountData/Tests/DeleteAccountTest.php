<?php

use App\Modules\AccountData\Notifications\AccountDeleted;
use App\Modules\Admin\Actions\CloseWorkspace;
use App\Modules\Admin\Actions\RestoreUser;
use App\Modules\Admin\Actions\RestoreWorkspace;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/Helpers.php';

beforeEach(fn () => Notification::fake());

it('needs a sign-in', function (string $method, string $uri) {
    fresh()->json($method, $uri)->assertApiError(401, 'unauthenticated')->assertContract();
})->with([
    ['GET', '/api/v1/me/deletion'],
    ['DELETE', '/api/v1/me'],
    ['GET', '/api/v1/me/data-export'],
    ['POST', '/api/v1/me/data-export'],
    ['POST', '/api/v1/me/data-export/link'],
]);

it('says what deleting the account would do', function () {
    $user = User::factory()->create();
    $alone = Tenants::workspace($user, ['name' => 'Mine alone']);
    $shared = Tenants::workspace($user, ['name' => 'With others']);
    Tenants::member($shared);
    Tenants::member($shared, Role::VIEWER);
    $joined = Tenants::workspace(null, ['name' => 'Of somebody else']);
    Tenants::member($joined, user: $user);
    Tenants::workspace(null, ['name' => 'Not mine']);
    signedInBrowser($user);

    fresh()->getJson('/api/v1/me/deletion')->assertOk()->assertContract()->assertExactJson(['data' => [
        'days' => 30,
        'owned' => [['id' => $alone->id, 'name' => 'Mine alone', 'other_members' => 0], ['id' => $shared->id, 'name' => 'With others', 'other_members' => 2]],
        'joined' => [['id' => $joined->id, 'name' => 'Of somebody else']],
    ]]);
});

it('closes the account at once and keeps it for thirty days', function () {
    $this->travelTo('2027-01-10 12:00:00');
    $user = User::factory()->create(['locale' => 'en']);
    $own = Tenants::workspace($user);
    $joined = Tenants::workspace();
    Tenants::member($joined, user: $user);
    $token = fresh()->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel', 'platform' => 'android'])->json('data.token');
    signedInBrowser($user);

    fresh()->deleteJson('/api/v1/me', ['password' => 'password'])->assertNoContent()->assertContract();

    $gone = User::withTrashed()->find($user->id);
    expect($gone->trashed())->toBeTrue()
        ->and($gone->purge_after->toDateTimeString())->toBe('2027-02-09 12:00:00')
        ->and($gone->email)->toBe($user->email)
        ->and(UserDevice::query()->where('user_id', $user->id)->whereNull('revoked_at')->exists())->toBeFalse()
        ->and(Workspace::withTrashed()->find($own->id)->trashed())->toBeTrue()
        ->and(Workspace::withTrashed()->find($own->id)->purge_after->toDateTimeString())->toBe('2027-02-09 12:00:00')
        ->and($joined->refresh()->trashed())->toBeFalse()
        ->and(Tenants::within($joined, fn () => WorkspaceMember::query()->where('user_id', $user->id)->exists()))->toBeFalse()
        ->and(Tenants::within($joined, fn () => ActivityLog::query()->where('action', 'member.removed')->sole()->user_id))->toBe($user->id)
        ->and(Tenants::within($own, fn () => ActivityLog::query()->where('action', 'workspace.deleted')->sole()->user_id))->toBe($user->id);

    Notification::assertSentTo($gone, AccountDeleted::class, function (AccountDeleted $mail) use ($gone): bool {
        $text = json_encode($mail->toMail($gone)->viewData);

        return str_ends_with($mail->url, '/en/support') && str_contains((string) $text, '2027-02-09');
    });

    // Signed out here and on the phone, and nobody signs in again, asks for a link or takes the address.
    fresh()->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    asDevice($token)->getJson('/api/v1/me')->assertApiError(401, 'unauthenticated');
    asSomebodyNew();
    asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertApiError(422, 'invalid_credentials');
    fresh()->postJson('/api/v1/auth/register', ['name' => 'Again', 'email' => $user->email, 'password' => 'password-2'])->assertValidationFailed(['email']);
});

it('does not write that an account is deleted when it is back, or gone for good', function () {
    $user = User::factory()->create();
    $mail = new AccountDeleted('https://app.test/support', '2027-02-09');
    $gone = fn (?string $purgeAfter): User => $user->forceFill(['purge_after' => $purgeAfter]);
    expect($mail->shouldSend($gone('2027-02-09 12:00:00')))->toBeTrue()
        ->and($mail->shouldSend($gone(null)))->toBeFalse()
        // Restored, and deleted again later: that has an email of its own.
        ->and($mail->shouldSend($gone('2027-03-01 12:00:00')))->toBeFalse();
});

it('wants the right password', function () {
    $user = signedInBrowser();

    fresh()->deleteJson('/api/v1/me')->assertValidationFailed(['password'])->assertContract();
    fresh()->deleteJson('/api/v1/me', ['password' => 'wrong'])->assertValidationFailed(['password'])->assertContract();
    expect($user->refresh()->trashed())->toBeFalse();
});

it('leaves a workspace that others work in alone, and everything else with it', function () {
    $user = User::factory()->create();
    $alone = Tenants::workspace($user);
    $shared = Tenants::workspace($user, ['name' => 'With others']);
    $other = Tenants::member($shared, Role::ADMIN);
    signedInBrowser($user);

    $response = fresh()->deleteJson('/api/v1/me', ['password' => 'password'])->assertApiError(409, 'workspaces_have_members')->assertContract();
    expect($response->json('error.details.workspaces'))->toBe([['id' => $shared->id, 'name' => 'With others']])
        ->and($user->refresh()->trashed())->toBeFalse()
        ->and($alone->refresh()->trashed())->toBeFalse();

    // Handed over, it stays with the others.
    $member = Tenants::within($shared, fn () => WorkspaceMember::query()->where('user_id', $other->id)->sole());
    Tenants::as($this, $user, $shared)->patchJson("/api/v1/members/{$member->id}", ['role_id' => Role::system(Role::OWNER)->id])->assertOk();
    signedInBrowser($user);
    fresh()->deleteJson('/api/v1/me', ['password' => 'password'])->assertNoContent();
    expect($shared->refresh()->trashed())->toBeFalse()->and($alone->refresh()->trashed())->toBeTrue();
});

it('asks somebody with two-factor authentication to confirm it', function (string $method, string $uri) {
    $user = User::factory()->withTwoFactor()->create();
    $this->actingAs($user, 'sanctum');

    $this->json($method, $uri, ['password' => 'password'])->assertApiError(403, 'two_factor_required')->assertContract();
    expect($user->refresh()->trashed())->toBeFalse();
})->with([['DELETE', '/api/v1/me'], ['POST', '/api/v1/me/data-export'], ['POST', '/api/v1/me/data-export/link']]);

it('does not delete whoever runs the platform', function () {
    $user = signedInBrowser();
    $user->forceFill(['super_admin_at' => now()])->save();

    fresh()->deleteJson('/api/v1/me', ['password' => 'password'])->assertApiError(422, 'super_admin_cannot_delete')->assertContract();
    expect($user->refresh()->trashed())->toBeFalse();
});

it('dates a workspace its owner closes, and not one support closed', function () {
    $this->travelTo('2027-01-10 12:00:00');
    $byOwner = Tenants::workspace();
    Tenants::as($this, $byOwner->owner, $byOwner)->deleteJson("/api/v1/workspaces/{$byOwner->id}")->assertNoContent();
    expect(Workspace::withTrashed()->find($byOwner->id)->purge_after->toDateString())->toBe('2027-02-09');

    $bySupport = Tenants::workspace();
    $admin = User::factory()->create()->forceFill(['super_admin_at' => now()]);
    $admin->save();
    app(CloseWorkspace::class)->handle($admin, $bySupport, 'A reason');
    expect(Workspace::withTrashed()->find($bySupport->id)->purge_after)->toBeNull();
});

it('can be taken back by support, workspace by workspace', function () {
    $user = User::factory()->create();
    $workspace = Tenants::workspace($user);
    $earlier = Tenants::workspace($user);
    Tenants::as($this, $user, $earlier)->deleteJson("/api/v1/workspaces/{$earlier->id}")->assertNoContent();
    $this->travel(3)->days();
    signedInBrowser($user);
    fresh()->deleteJson('/api/v1/me', ['password' => 'password'])->assertNoContent();
    $admin = User::factory()->create()->forceFill(['super_admin_at' => now()]);
    $admin->save();

    app(RestoreUser::class)->handle($admin, User::withTrashed()->find($user->id));

    // Closed still, and safe. What they had closed before goes on.
    expect($user->refresh()->purge_after)->toBeNull()->and($user->trashed())->toBeFalse()
        ->and(Workspace::withTrashed()->find($workspace->id)->purge_after)->toBeNull()
        ->and(Workspace::withTrashed()->find($workspace->id)->trashed())->toBeTrue()
        ->and(Workspace::withTrashed()->find($earlier->id)->purge_after)->not->toBeNull();

    app(RestoreWorkspace::class)->handle($admin, Workspace::withTrashed()->find($earlier->id));
    expect($earlier->refresh()->purge_after)->toBeNull()->and($earlier->trashed())->toBeFalse();
});
