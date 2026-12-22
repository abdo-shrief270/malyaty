<?php

namespace App\Modules\Kernel\Activity;

use Illuminate\Support\Facades\Context;

/**
 * Whether the signed-in user is really somebody else at work: a super-admin who acts as them, for support. The
 * module that impersonates says so here, and the activity log writer marks every entry with it, so what support did
 * never reads as the user's own doing.
 *
 * The marker lives in Laravel's hidden context: it follows the jobs and queued listeners of the request to the
 * worker, which starts every job with the context that job was queued with and nothing else, and it is never
 * written to the application log.
 */
final class ImpersonationContext
{
    private const string KEY = 'kernel.impersonation';

    /**
     * @param  string  $impersonatorId  the user who really acts
     * @param  string  $impersonationId  the record of the impersonation, in the module that keeps it
     */
    public function begin(string $impersonatorId, string $impersonationId): void
    {
        Context::addHidden(self::KEY, ['by' => $impersonatorId, 'id' => $impersonationId]);
    }

    public function forget(): void
    {
        Context::forgetHidden(self::KEY);
    }

    /** The user who really acts, or null when the signed-in user does. */
    public function impersonatorId(): ?string
    {
        return $this->read('by');
    }

    public function impersonationId(): ?string
    {
        return $this->read('id');
    }

    private function read(string $part): ?string
    {
        $marker = Context::getHidden(self::KEY);
        $value = is_array($marker) ? ($marker[$part] ?? null) : null;

        return is_string($value) ? $value : null;
    }
}
