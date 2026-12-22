<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\Platform;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Support\CapabilitiesCache;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Switches a module on or off for one workspace, for support. The rules are the Entitlements module's: what the
 * module requires comes on with it, a module others need cannot go off, and the plan and the type of workspace
 * still decide what is possible (`module_required`, `module_unavailable` and `module_is_core` pass through as they
 * are). The workspace's own activity log has the change, with the admin as the actor.
 */
final class SwitchWorkspaceModule
{
    /**
     * `enabled_via` for a switch thrown by hand. The column knows onboarding, manual, auto and suggestion: there is
     * no value for "by the platform", and `manual` is the true one of the four. `enabled_by` names the admin.
     */
    public const string VIA = 'manual';

    public function __construct(
        private readonly Platform $platform,
        private readonly SwitchModule $switch,
        private readonly CapabilitiesCache $capabilities,
        private readonly AdminAudit $audit,
    ) {}

    /** @return list<string> the module keys that changed now; empty when nothing had to change */
    public function handle(User $admin, Workspace $workspace, string $moduleKey, bool $enabled): array
    {
        $changed = $this->platform->within($workspace, $admin, fn (): array => DB::transaction(function () use ($admin, $workspace, $moduleKey, $enabled): array {
            $changed = $enabled ? $this->switch->enable($moduleKey, self::VIA) : $this->switch->disable($moduleKey);

            if ($changed !== []) {
                $this->audit->record($admin, $enabled ? 'workspace.module_enabled' : 'workspace.module_disabled', $workspace, [
                    'module' => $moduleKey,
                    'changed' => $changed,
                ]);
            }

            return $changed;
        }));

        // The Entitlements action drops the cached capabilities before this transaction commits, so a member's request
        // in between could cache the old state again. Dropped once more now that the change is there to read.
        if ($changed !== []) {
            $this->capabilities->forgetWorkspace($workspace->id);
        }

        return $changed;
    }
}
