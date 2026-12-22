<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Models\Impersonation;
use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Actions\RevokeDevice;
use App\Modules\Auth\Models\UserDevice;
use Illuminate\Support\Facades\DB;

/**
 * Closes the record of an impersonation: the row gets its end, the session's row among the user's devices is signed
 * out, and the stop is written to the audit trail. The browser session itself is the caller's business. Closing
 * twice does nothing, so every path that notices an end may call this.
 */
final class CloseImpersonation
{
    public function __construct(private readonly RevokeDevice $revoke, private readonly AdminAudit $audit) {}

    /**
     * @param  string  $reason  one of Impersonation::STOPPED, EXPIRED, SESSION_ENDED
     * @param  bool  $fromRequest  false when a scheduled job noticed the end, not a request of the session
     * @return bool false when it was closed already
     */
    public function handle(Impersonation $impersonation, string $reason, bool $fromRequest = true): bool
    {
        return DB::transaction(function () use ($impersonation, $reason, $fromRequest): bool {
            $closed = Impersonation::query()->whereKey($impersonation->id)->whereNull('ended_at')
                ->update(['ended_at' => now(), 'ended_reason' => $reason]);
            if ($closed === 0) {
                return false;
            }
            $impersonation->refresh();

            $device = $impersonation->device_id === null ? null : UserDevice::query()->whereNull('revoked_at')->find($impersonation->device_id);
            if ($device !== null) {
                $this->revoke->handle($device);
            }

            $this->audit->record($impersonation->admin, 'impersonation.stopped', $impersonation->user, [
                'impersonation' => $impersonation->id,
                'ended' => $reason,
                'started_at' => $impersonation->started_at->toIso8601ZuluString(),
                'minutes' => (int) $impersonation->started_at->diffInMinutes($impersonation->ended_at),
            ], $fromRequest);

            return true;
        });
    }
}
