<?php

namespace App\Modules\Entitlements\Listeners;

use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Support\PersonaDefaults;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Events\WorkspaceCreated;

/** A new workspace has the modules on that who it is for needs. Runs after StartDefaultPlan: one the plan does not have stays off. */
final class SwitchOnPersonaModules
{
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly SwitchModule $switch,
    ) {}

    public function handle(WorkspaceCreated $event): void
    {
        foreach (PersonaDefaults::modules($event->workspace) as $key) {
            $module = $this->modules->find($key);
            if ($module !== null && $this->entitlements->unavailableBecause($module) === null) {
                $this->switch->enable($key, 'onboarding');
            }
        }
    }
}
