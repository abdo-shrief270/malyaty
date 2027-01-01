<?php

namespace App\Modules\Entitlements\Support;

use App\Modules\Entitlements\Models\UserUiPrefs;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;

/**
 * Builds what `GET /me/capabilities` answers: the only source the clients build their UI from
 * (docs/04-modules-and-onboarding.md §3, CLAUDE.md rule 6).
 */
final class CapabilitiesBuilder
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ModuleRegistry $modules,
        private readonly ModuleStates $states,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly PlanQuota $quota,
        private readonly CapabilitiesCache $cache,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $workspace = $this->context->requireWorkspace();
        $userId = (string) $this->context->userId();

        $permissions = $this->context->permissions();
        sort($permissions);
        $plan = $this->entitlements->plan();
        $tenant = $workspace instanceof Workspace ? $workspace : null;
        $ui = $this->cache->remember(
            $workspace->workspaceId(),
            $userId,
            // Of the plan only its modules shape this part; its limits are read fresh below.
            [implode(',', $permissions), $plan->id, implode(',', $plan->modules), $this->modules->fingerprint(), (string) $tenant?->persona, $this->entitlements->pausesFingerprint()],
            fn () => $this->ui(UserUiPrefs::of($userId), $tenant),
        );

        $limits = [];
        foreach ($this->quota->usage() as $usage) {
            $limits[$usage['metric']] = ['used' => $usage['used'], 'limit' => $usage['limit'], 'period' => $usage['period']];
        }

        return [
            'workspace' => [
                'id' => $workspace->workspaceId(),
                'type' => $workspace->workspaceType(),
                'base_currency' => $workspace->baseCurrency(),
                'budget_mode' => $tenant->budget_mode ?? 'none',
            ],
            'role' => $this->context->role(),
            'permissions' => $this->context->permissions(),
            ...$ui,
            // Cast here, not in what is remembered: the cache gives no objects back.
            'modules' => (object) $ui['modules'],
            'fields' => (object) $ui['fields'],
            // Usage moves with every metered call, so it is read fresh.
            'limits' => (object) $limits,
        ];
    }

    /**
     * The part that only changes with the modules, the plan, the persona, the role or the member's preferences.
     *
     * @return array<string, mixed>
     */
    private function ui(UserUiPrefs $prefs, ?Workspace $workspace): array
    {
        $states = $this->states->all($prefs->hidden_modules);
        $in = fn (string $state) => array_filter($this->modules->features(), fn (Manifest $manifest) => $states[$manifest->key]['state'] === $state);
        $enabled = $in(ModuleStates::ENABLED);

        $nav = [];
        foreach ($enabled as $manifest) {
            foreach ($manifest->nav as $entry) {
                if ($this->allowed($entry['permission'])) {
                    $nav[] = ['key' => $entry['key'], 'route' => $entry['route'], 'icon' => $entry['icon'], 'order' => $entry['order']];
                }
            }
        }
        usort($nav, fn (array $a, array $b) => [$a['order'], $a['key']] <=> [$b['order'], $b['key']]);
        $nav = $this->arrange($nav, $prefs->nav_order !== [] || $workspace === null ? $prefs->nav_order : PersonaDefaults::nav($workspace));

        $navMore = [];
        foreach ($in(ModuleStates::AVAILABLE) as $manifest) {
            foreach ($manifest->nav as $entry) {
                $navMore[] = ['key' => $entry['key'], 'module' => $manifest->key, 'order' => $entry['order']];
            }
        }
        usort($navMore, fn (array $a, array $b) => [$a['order'], $a['key']] <=> [$b['order'], $b['key']]);

        $widgets = [];
        $quickActions = [];
        foreach ($enabled as $manifest) {
            foreach ($manifest->widgets as $widget) {
                if ($this->allowed($widget['permission'])) {
                    $widgets[] = ['key' => $widget['key'], 'size' => $widget['size']];
                }
            }
            // Quick actions add something, so a member who cannot create in the module does not get them.
            // A module with several kinds of records names the kind first (`dues.receivable`) when that has a key of its own.
            foreach ($manifest->quickActions as $action) {
                $needed = array_intersect([$manifest->key.'.create', strstr($action, '.', true).'.create'], $manifest->permissions);
                if (array_filter($needed, fn (string $permission) => ! $this->context->can($permission)) === []) {
                    $quickActions[] = $action;
                }
            }
        }
        $layout = $prefs->dashboard_layout;
        $hiddenWidgets = $layout['hidden'] ?? [];
        $widgets = $this->arrange(array_values(array_filter($widgets, fn (array $widget) => ! in_array($widget['key'], $hiddenWidgets, true))), $layout['order'] ?? []);

        // A member who picked their quick actions gets those, as far as they are still allowed.
        $allActions = array_values(array_unique($quickActions));
        if ($prefs->quick_actions !== []) {
            $quickActions = array_values(array_intersect($prefs->quick_actions, $quickActions));
        } elseif ($workspace !== null) {
            $quickActions = PersonaDefaults::quickActions($workspace, $allActions);
        }

        $fields = [];
        foreach ($this->modules->features() as $manifest) {
            foreach ($manifest->fields as $field) {
                $fields[$field] = ($fields[$field] ?? false) || $states[$manifest->key]['state'] === ModuleStates::ENABLED;
            }
        }

        return [
            'modules' => $states,
            'nav' => array_map(fn (array $entry) => ['key' => $entry['key'], 'route' => $entry['route'], 'icon' => $entry['icon']], $nav),
            'nav_more' => array_map(fn (array $entry) => ['key' => $entry['key'], 'module' => $entry['module']], $navMore),
            'widgets' => $widgets,
            'quick_actions' => array_values(array_unique($quickActions)),
            'quick_actions_more' => array_values(array_diff($allActions, $quickActions)),
            'fields' => $fields,
        ];
    }

    private function allowed(?string $permission): bool
    {
        return $permission === null || $this->context->can($permission);
    }

    /**
     * Puts the entries the member ordered first, in their order, and leaves the rest as they are.
     *
     * @template T of array{key: string}
     *
     * @param  list<T>  $entries
     * @param  list<string>  $order
     * @return list<T>
     */
    private function arrange(array $entries, array $order): array
    {
        $position = array_flip($order);
        $first = array_filter($entries, fn (array $entry) => isset($position[$entry['key']]));
        $rest = array_filter($entries, fn (array $entry) => ! isset($position[$entry['key']]));
        usort($first, fn (array $a, array $b) => $position[$a['key']] <=> $position[$b['key']]);

        return [...$first, ...array_values($rest)];
    }
}
