<?php

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Http\Resources\UserRef;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Kernel\Modules\ModuleRegistry;

/**
 * The module flags of the platform: every feature module of the registry, the plans that include it and how many
 * open workspaces have it on. A module is on for a workspace when the workspace switched it on and its plan
 * includes it, as the Entitlements module decides it; a core module is on everywhere.
 */
final class ModuleOverview
{
    private ?int $open = null;

    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly PlanDirectory $plans,
        private readonly WorkspaceFacts $facts,
    ) {}

    public function openWorkspaces(): int
    {
        return $this->open ??= $this->facts->openWorkspaces();
    }

    /**
     * @return list<array{key: string, core: bool, requires: list<string>, required_by: list<string>, workspace_types: list<string>, plans: list<string>, workspaces_enabled: int, pause: array{since: string, by: array<string, string>|null, message: array{ar: string, en: string}}|null}>
     */
    public function all(): array
    {
        $switchedOn = $this->facts->workspacesPerModuleAndPlan();
        $plans = $this->plans->all()->sortBy('key')->values();
        $pauses = ModulePause::query()->with('pausedBy')->get()->keyBy('module_key');

        $overview = [];
        foreach ($this->modules->features() as $key => $manifest) {
            $including = $plans->filter(fn (Plan $plan) => $manifest->alwaysOn() || $plan->includes($key));

            $enabled = 0;
            foreach ($switchedOn[$key] ?? [] as $planId => $workspaces) {
                // A workspace without a subscription is on the default plan.
                $plan = $this->plans->find($planId === '' ? null : (string) $planId);
                $enabled += $plan !== null && $plan->includes($key) ? $workspaces : 0;
            }

            $pause = $pauses->get($key);
            $overview[] = [
                'key' => $key,
                'core' => $manifest->alwaysOn(),
                'requires' => $manifest->requires,
                'required_by' => $this->modules->dependantsOf($key),
                'workspace_types' => $manifest->workspaceTypes,
                'plans' => array_values($including->map(fn (Plan $plan) => $plan->key)->all()),
                'workspaces_enabled' => $manifest->alwaysOn() ? $this->openWorkspaces() : $enabled,
                'pause' => $pause === null ? null : [
                    'since' => $pause->paused_at->toIso8601ZuluString(),
                    'by' => $pause->pausedBy === null ? null : UserRef::of($pause->pausedBy),
                    // As people read it, the standard sentence included.
                    'message' => ['ar' => $pause->message('ar'), 'en' => $pause->message('en')],
                ],
            ];
        }

        return $overview;
    }

    /** @return array<string, mixed>|null one entry of all() */
    public function one(string $moduleKey): ?array
    {
        return array_find($this->all(), fn (array $module): bool => $module['key'] === $moduleKey);
    }
}
