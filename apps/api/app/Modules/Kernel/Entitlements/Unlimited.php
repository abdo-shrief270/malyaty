<?php

namespace App\Modules\Kernel\Entitlements;

/** The default until the Entitlements module is loaded: every module on, nothing limited. */
final class Unlimited implements ModuleGate, Quota
{
    public function enabled(string $moduleKey): bool
    {
        return true;
    }

    public function pausedMessage(string $moduleKey): ?string
    {
        return null;
    }

    public function consume(string $metric, int $amount = 1): void {}

    public function ensureRoom(string $metric, int $current, int $adding = 1): void {}

    public function release(string $metric, int $amount = 1): void {}
}
