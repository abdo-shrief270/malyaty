<?php

namespace App\Modules\Kernel\Entitlements;

/**
 * Answers whether a module is on for the bound workspace. The Entitlements module binds the real implementation; until it
 * does, every module counts as on.
 */
interface ModuleGate
{
    /** The plan, the type of workspace and its own switch. Jobs, listeners and records that point at the module ask only this. */
    public function enabled(string $moduleKey): bool;

    /**
     * What people read, in the language of the request, while a super-admin has the module stopped for everybody. Null when it
     * is not, and when the module is not on here anyway. For what a person sees or does in the module, never for a job.
     */
    public function pausedMessage(string $moduleKey): ?string;
}
