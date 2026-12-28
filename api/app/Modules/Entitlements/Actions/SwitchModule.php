<?php

namespace App\Modules\Entitlements\Actions;

use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Support\CapabilitiesCache;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Switches a module on or off for the bound workspace (docs/04-modules-and-onboarding.md §1):
 *
 * - switching on also switches on everything the module requires;
 * - switching off is refused while a module that is on requires it, and the answer names those modules;
 * - switching off hides the module and blocks its routes. It never deletes data.
 */
final class SwitchModule
{
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly WorkspaceContext $context,
        private readonly CapabilitiesCache $cache,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  string  $via  how it came to be on: onboarding, manual, auto or suggestion
     * @return list<string> the keys that were switched on now, the module's requirements first
     */
    public function enable(string $moduleKey, string $via = 'manual'): array
    {
        $manifest = $this->feature($moduleKey);

        return $this->inTurn(fn (): array => $this->switchOn($manifest, $via));
    }

    /**
     * @return list<string> the keys that were switched off now: the module, or nothing when it was off already
     */
    public function disable(string $moduleKey): array
    {
        $manifest = $this->feature($moduleKey);
        if ($manifest->alwaysOn()) {
            throw ApiException::unprocessable('module_is_core', __('entitlements::errors.module_is_core'), ['module' => $moduleKey]);
        }

        return $this->inTurn(fn (): array => $this->switchOff($moduleKey));
    }

    /**
     * Two switches at once in a workspace take turns, and each decides on what the one before it left behind: both
     * would insert the same row otherwise, or one would switch off what the other just built on.
     *
     * @param  Closure(): list<string>  $switch
     * @return list<string>
     */
    private function inTurn(Closure $switch): array
    {
        $changed = DB::transaction(function () use ($switch): array {
            Workspace::withTrashed()->lockForUpdate()->findOrFail($this->context->requireId());
            $this->entitlements->forget();

            return $switch();
        });

        $this->entitlements->forget();
        if ($changed !== []) {
            $this->cache->forgetWorkspace($this->context->requireId());
        }

        return $changed;
    }

    /** @return list<string> */
    private function switchOn(Manifest $manifest, string $via): array
    {
        $moduleKey = $manifest->key;
        $wanted = [];
        foreach ([...$this->modules->requirementsOf($moduleKey), $moduleKey] as $key) {
            $needed = $this->modules->get($key);
            if ($needed->alwaysOn()) {
                continue;
            }
            $reason = $this->entitlements->unavailableBecause($needed);
            if ($reason !== null) {
                throw ApiException::unprocessable('module_unavailable', __('entitlements::errors.module_unavailable'), ['module' => $key, 'reason' => $reason]);
            }
            if (! $this->entitlements->switchedOn($key)) {
                $wanted[] = $key;
            }
        }

        if ($manifest->alwaysOn() || $wanted === []) {
            return [];
        }
        // Somebody may have switched it off while this waited for its turn, and what a person decided stays.
        if ($via === 'auto' && WorkspaceModule::query()->whereIn('module_key', $wanted)->where('enabled', false)->exists()) {
            return [];
        }

        foreach ($wanted as $key) {
            $row = WorkspaceModule::query()->firstOrNew(['module_key' => $key]);
            $row->fill(['enabled' => true, 'enabled_via' => $via, 'enabled_by' => $this->context->userId(), 'enabled_at' => now()])->save();
            $this->activity->record('module.enabled', $row, ['module' => $key, 'via' => $via]);
        }

        return $wanted;
    }

    /** @return list<string> */
    private function switchOff(string $moduleKey): array
    {
        $dependants = array_values(array_filter($this->modules->dependantsOf($moduleKey), fn (string $key) => $this->entitlements->switchedOn($key)));
        if ($dependants !== []) {
            throw ApiException::conflict('module_required', __('entitlements::errors.module_required'), ['module' => $moduleKey, 'dependants' => $dependants]);
        }

        $row = $this->entitlements->row($moduleKey);
        if ($row === null) {
            return [];
        }

        $row->update(['enabled' => false]);
        $this->activity->record('module.disabled', $row, ['module' => $moduleKey]);

        return [$moduleKey];
    }

    /** A module that exists and is shown as a feature. Platform modules are not found. */
    private function feature(string $moduleKey): Manifest
    {
        $manifest = $this->modules->find($moduleKey);

        return $manifest !== null && ! $manifest->system ? $manifest : throw ApiException::notFound();
    }
}
