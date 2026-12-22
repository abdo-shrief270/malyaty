<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\ImpersonationSession;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A super-admin starts acting as a user, for support: from here on this browser session is the user's, in the web
 * app and in the API, until the admin ends it or the time limit passes.
 *
 * Only a super-admin can start it, never on a super-admin (themself included), never on a suspended user and never
 * without a reason. The start is written to the audit trail with the reason, the address and the browser. The
 * user sees the session on their devices screen under a name that says it is support, not as a device of their
 * own, and can sign it out from there.
 */
final class StartImpersonation
{
    public const int REASON_MIN = 10;

    public const int REASON_MAX = 500;

    public function __construct(private readonly ImpersonationSession $sessions, private readonly AdminAudit $audit) {}

    public function handle(Request $request, User $admin, User $user, string $reason): Impersonation
    {
        $reason = trim($reason);

        // The route's gate checked this already. The action is the last line, whoever calls it.
        if (! SuperAdmins::isActive($admin) || ! $request->hasSession() || $this->sessions->isMarked($request)) {
            throw ApiException::forbidden('admin_forbidden', __('admin::errors.admin_forbidden'));
        }
        if (SuperAdmins::is($user)) {
            throw ApiException::unprocessable('cannot_impersonate_super_admin', __('admin::errors.cannot_impersonate_super_admin'));
        }
        if ($user->trashed()) {
            throw ApiException::unprocessable('cannot_impersonate_suspended', __('admin::errors.cannot_impersonate_suspended'));
        }
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            throw ValidationException::withMessages(['reason' => __('admin::validation.reason_length', ['min' => self::REASON_MIN, 'max' => self::REASON_MAX])]);
        }

        [$impersonation, $device] = DB::transaction(function () use ($request, $admin, $user, $reason): array {
            // The session's row on the user's devices screen, named in the user's language.
            $device = $user->devices()->create([
                'platform' => 'web',
                'name' => (string) __('admin::impersonation.device_name', ['app' => config('app.name')], $user->locale),
                'last_seen_at' => now(),
            ]);

            $impersonation = Impersonation::query()->create([
                'admin_id' => $admin->id,
                'user_id' => $user->id,
                'reason' => $reason,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500) ?: null,
                'device_id' => $device->id,
                'admin_device_id' => CompleteSignIn::currentDevice($request, $admin)?->id,
                'started_at' => now(),
                'expires_at' => now()->addMinutes(self::minutes()),
            ]);

            $this->audit->record($admin, 'impersonation.started', $user, [
                'impersonation' => $impersonation->id,
                'reason' => $reason,
                'expires_at' => $impersonation->expires_at->toIso8601ZuluString(),
            ]);

            return [$impersonation, $device];
        });

        $this->sessions->begin($request, $impersonation, $user, $device);

        return $impersonation->setRelation('admin', $admin)->setRelation('user', $user);
    }

    /** How long an impersonation lasts at most. */
    public static function minutes(): int
    {
        return max(1, (int) config('admin.impersonation.minutes', 30));
    }
}
