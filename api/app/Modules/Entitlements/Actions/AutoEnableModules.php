<?php

namespace App\Modules\Entitlements\Actions;

use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Modules\ModuleRegistry;

/**
 * Something happened that switches a module on by itself (docs/04-modules-and-onboarding.md §2 and §5): an account in
 * a foreign currency was created, so the workspace gets `multi_currency`. The module that owns the event calls this:
 *
 *     $switchedOn = $autoEnable->handle('account.created', ['type' => 'credit_card', 'currency' => 'foreign']);
 *
 * It reads `auto_enable_on` of every manifest: `<event>`, or `<event>:<attribute>=<value>` with more pairs after commas,
 * all of which must match. Whether the member may switch modules does not matter: the event does it, not they.
 *
 * Skipped without an error: a module the plan or the type of workspace does not have, and a module this workspace has
 * switched off before, by hand or by undoing this.
 *
 * Call it after the transaction that stored the record. Switching locks the workspace's row, which the insert of any
 * tenant row already shares: two members creating at once would each wait for the other.
 */
final class AutoEnableModules
{
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly SwitchModule $switch,
    ) {}

    /**
     * @param  array<string, string>  $attributes
     * @return list<string> the keys that were switched on now, for the notice with its undo
     */
    public function handle(string $event, array $attributes = []): array
    {
        $switchedOn = [];
        foreach ($this->modules->features() as $module) {
            $wanted = array_filter($module->autoEnableOn, fn (string $trigger) => self::matches($trigger, $event, $attributes)) !== [];
            if ($wanted && ! $module->alwaysOn() && $this->mayStart($module->key)) {
                $switchedOn = [...$switchedOn, ...$this->switch->enable($module->key, 'auto')];
            }
        }

        return $switchedOn;
    }

    /** The module and all it requires: available here, and none of them switched off by somebody. */
    private function mayStart(string $moduleKey): bool
    {
        $keys = [...$this->modules->requirementsOf($moduleKey), $moduleKey];
        foreach ($keys as $key) {
            if ($this->entitlements->unavailableBecause($this->modules->get($key)) !== null) {
                return false;
            }
        }

        return ! WorkspaceModule::query()->whereIn('module_key', $keys)->where('enabled', false)->exists();
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private static function matches(string $trigger, string $event, array $attributes): bool
    {
        [$name, $conditions] = [...explode(':', $trigger, 2), ''];
        if ($name !== $event) {
            return false;
        }
        foreach (array_filter(explode(',', $conditions)) as $condition) {
            [$attribute, $value] = [...explode('=', $condition, 2), ''];
            if (($attributes[$attribute] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }
}
