<?php

namespace App\Modules\Entitlements\Http\Controllers;

use App\Modules\Entitlements\Actions\SwitchModule;
use App\Modules\Entitlements\Models\UserUiPrefs;
use App\Modules\Entitlements\Support\ModuleStates;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The features page (docs/04-modules-and-onboarding.md §5): every module with its state and its switch. */
final class ModuleController
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly ModuleStates $states,
    ) {}

    public function index(): JsonResponse
    {
        $this->context->authorize('entitlements.view');

        return new JsonResponse(['data' => $this->list()]);
    }

    public function update(Request $request, string $key, SwitchModule $switch): JsonResponse
    {
        $this->context->authorize('entitlements.manage');
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $changed = [];
        if (filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
            $changed = $switch->enable($key);
        } else {
            $wasOn = $this->entitlements->switchedOn($key);
            $switch->disable($key);
            $changed = $wasOn ? [$key] : [];
        }

        return new JsonResponse(['data' => $this->list(), 'meta' => ['changed' => $changed]]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(): array
    {
        $hidden = UserUiPrefs::of((string) $this->context->userId())->hidden_modules;

        $list = [];
        foreach ($this->modules->features() as $key => $manifest) {
            $state = $this->states->of($manifest, $hidden);
            $row = $this->entitlements->row($key);

            $list[] = [
                'key' => $key,
                'core' => $manifest->core,
                'requires' => $manifest->requires,
                // The modules that are on and need this one: while there are any, it cannot be switched off.
                'required_by' => array_values(array_filter($this->modules->dependantsOf($key), fn (string $dependant) => $this->entitlements->enabled($dependant))),
                'workspace_types' => $manifest->workspaceTypes,
                'state' => $state['state'],
                'reason' => $state['reason'] ?? null,
                'enabled' => $this->entitlements->enabled($key),
                'enabled_via' => $row?->enabled_via,
                'hidden' => in_array($key, $hidden, true),
            ];
        }

        return $list;
    }
}
