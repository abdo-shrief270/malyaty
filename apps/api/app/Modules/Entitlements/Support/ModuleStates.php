<?php

namespace App\Modules\Entitlements\Support;

use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/**
 * The state of every feature module for the acting member (docs/04-modules-and-onboarding.md §3):
 *
 *   enabled      plan, workspace and role all allow it
 *   available    off, and could be switched on by someone with rights
 *   hidden       on, but this member hid it for themself
 *   unavailable  the plan, the type of workspace or the member's role forbids it (`reason` says which),
 *                or it would be on and is stopped for everybody for now (`paused`, with a `message` for people)
 */
final class ModuleStates
{
    public const string ENABLED = 'enabled';

    public const string AVAILABLE = 'available';

    public const string HIDDEN = 'hidden';

    public const string UNAVAILABLE = 'unavailable';

    public const string REASON_ROLE = 'role';

    public const string REASON_PAUSED = 'paused';

    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly WorkspaceContext $context,
    ) {}

    /**
     * @param  list<string>  $hiddenModules  the member's own `hidden_modules`
     * @return array<string, array{state: string, reason?: string, message?: string}>
     */
    public function all(array $hiddenModules): array
    {
        $states = [];
        foreach ($this->modules->features() as $key => $manifest) {
            $states[$key] = $this->of($manifest, $hiddenModules);
        }

        return $states;
    }

    /**
     * @param  list<string>  $hiddenModules
     * @return array{state: string, reason?: string, message?: string}
     */
    public function of(Manifest $manifest, array $hiddenModules): array
    {
        $reason = $this->entitlements->unavailableBecause($manifest) ?? ($this->roleAllows($manifest) ? null : self::REASON_ROLE);
        if ($reason !== null) {
            return ['state' => self::UNAVAILABLE, 'reason' => $reason];
        }

        if (! $manifest->alwaysOn() && ! $this->entitlements->switchedOn($manifest->key)) {
            return ['state' => self::AVAILABLE];
        }

        $paused = $this->entitlements->pausedMessage($manifest->key);
        if ($paused !== null) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::REASON_PAUSED, 'message' => $paused];
        }

        // Core modules cannot be hidden: the app has no home without them.
        return ['state' => ! $manifest->core && in_array($manifest->key, $hiddenModules, true) ? self::HIDDEN : self::ENABLED];
    }

    /** A member who holds none of a module's permission keys has no use for it. */
    private function roleAllows(Manifest $manifest): bool
    {
        if ($manifest->permissions === []) {
            return true;
        }

        return array_any($manifest->permissions, fn (string $permission) => $this->context->can($permission));
    }
}
