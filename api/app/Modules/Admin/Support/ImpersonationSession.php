<?php

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Models\Impersonation;
use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use Illuminate\Auth\RequestGuard;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\TransientToken;

/**
 * The browser session of a super-admin who acts as a user. Only the session is handled here; the rules are in the
 * Actions (StartImpersonation, StopImpersonation, CloseImpersonation).
 *
 * While it lasts, the session's signed-in user is the impersonated user, so the web app and the API see exactly what
 * that user sees. A marker in the session says that it is impersonated and points at its `admin_impersonations` row;
 * of the admin the session keeps only which of their devices it was. The marker is trusted only together with its
 * row: the row must be open, for this user, started by somebody who still is a super-admin, and neither of them
 * has signed the session's device out.
 */
final class ImpersonationSession
{
    public const string KEY = 'admin.impersonation';

    /** The session guard behind Sanctum's cookie sessions. */
    public const string GUARD = 'web';

    public function isMarked(Request $request): bool
    {
        return $request->hasSession() && $request->session()->has(self::KEY);
    }

    /** The row the marker points at, open or not. */
    public function marked(Request $request): ?Impersonation
    {
        $marker = $this->isMarked($request) ? $request->session()->get(self::KEY) : null;
        $id = is_array($marker) ? ($marker['id'] ?? null) : null;

        return is_string($id) ? Impersonation::query()->find($id) : null;
    }

    /** The open impersonation of this session, or null when the session is not impersonated or its marker is stale. */
    public function current(Request $request): ?Impersonation
    {
        $impersonation = $this->marked($request);
        if ($impersonation === null || ! $impersonation->isOpen()) {
            return null;
        }

        $user = $this->guard()->user();
        $admin = User::query()->find($impersonation->admin_id);

        return $user instanceof User && $user->id === $impersonation->user_id
            && $admin !== null && SuperAdmins::isActive($admin)
            && $this->devicesSignedIn($request, $impersonation)
            ? $impersonation
            : null;
    }

    /**
     * The user may sign the support session out from their devices screen, and the admin (or a change of the admin's
     * password) may sign out the browser this started in: either ends it.
     */
    private function devicesSignedIn(Request $request, Impersonation $impersonation): bool
    {
        $adminDevice = $this->adminDevice($request);
        $devices = [$impersonation->device_id, ...($adminDevice === null ? [] : [$adminDevice])];

        return UserDevice::query()->whereIn('id', $devices)->whereNull('revoked_at')->count() === count($devices);
    }

    /** The device row the admin's own session had before it became the user's. */
    private function adminDevice(Request $request): ?string
    {
        $marker = $request->session()->get(self::KEY);
        $device = is_array($marker) ? ($marker['admin_device'] ?? null) : null;

        return is_string($device) ? $device : null;
    }

    /** Makes the session the user's and marks it. Nothing else of the admin's session is carried over. */
    public function begin(Request $request, Impersonation $impersonation, User $user, UserDevice $device): void
    {
        $session = $request->session();
        $adminDevice = $session->get(CompleteSignIn::SESSION_DEVICE);

        // A recent second factor, an intended URL: none of it belongs to the user.
        $session->flush();
        $this->signIn($request, $user);

        // The Auth module tracks a browser session by its device row: this one is the row made for the impersonation.
        $session->put(CompleteSignIn::SESSION_DEVICE, $device->id);
        $session->put(self::KEY, ['id' => $impersonation->id, 'admin_device' => is_string($adminDevice) ? $adminDevice : null]);
    }

    /** Makes the session the admin's again, on the device row it had before. */
    public function giveBack(Request $request, User $admin): void
    {
        $session = $request->session();
        $adminDevice = $this->adminDevice($request);

        // Nothing of the user's session stays, and the admin proves the second factor again before a change.
        $session->flush();
        $this->signIn($request, $admin);

        if ($adminDevice !== null) {
            $session->put(CompleteSignIn::SESSION_DEVICE, $adminDevice);
        }
    }

    /**
     * Signs the session out; nobody stays signed in. Only this browser is touched: the user's "remember me" on
     * their own devices keeps working, which a full logout of the user would end.
     */
    public function signOut(Request $request): void
    {
        $this->guard()->logoutCurrentDevice();

        // The guard that answered this request still holds the user it found.
        $sanctum = Auth::guard('sanctum');
        if ($sanctum instanceof RequestGuard) {
            $sanctum->forgetUser();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * Writes the user into the session without a sign-in: no Login event fires, so nothing that greets a user who
     * signed in (a "new sign-in" email, a last-login stamp) takes this for one.
     */
    private function signIn(Request $request, User $user): void
    {
        $guard = $this->guard();
        $session = $request->session();

        $session->put($guard->getName(), $user->getAuthIdentifier());
        $session->migrate(true);
        $session->regenerateToken();
        $guard->setUser($user);

        // Sanctum signs a browser session out when this hash is not the signed-in user's.
        $session->put('password_hash_'.self::GUARD, $guard->hashPasswordForCookie($user->getAuthPassword()));

        // The rest of this request sees the same user as the next one will.
        Auth::guard('sanctum')->setUser($user->withAccessToken(new TransientToken));
    }

    private function guard(): SessionGuard
    {
        return Auth::guard(self::GUARD);
    }
}
