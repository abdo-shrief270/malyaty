<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Models\Impersonation;

/**
 * Closes the impersonations whose time ran out without another request of their session (the admin closed the
 * browser), so the audit trail has a stop for every start and the row leaves the user's devices screen. Run by the
 * scheduler.
 */
final class CloseExpiredImpersonations
{
    public function __construct(private readonly CloseImpersonation $close) {}

    /** @return int how many were closed */
    public function handle(): int
    {
        $closed = 0;
        Impersonation::query()->whereNull('ended_at')->where('expires_at', '<=', now())->with(['admin', 'user'])
            ->chunkById(100, function ($impersonations) use (&$closed): void {
                foreach ($impersonations as $impersonation) {
                    $closed += (int) $this->close->handle($impersonation, Impersonation::EXPIRED, fromRequest: false);
                }
            });

        return $closed;
    }
}
