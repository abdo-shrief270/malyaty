<?php

namespace App\Modules\Kernel\Entitlements;

/**
 * Answers whether a module is switched on for the bound workspace. The Entitlements module binds the real
 * implementation; until it does, every module counts as on.
 */
interface ModuleGate
{
    public function enabled(string $moduleKey): bool;
}
