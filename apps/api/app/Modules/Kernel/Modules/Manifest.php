<?php

namespace App\Modules\Kernel\Modules;

use InvalidArgumentException;

/**
 * One module's manifest, read from its module.php (docs/04-modules-and-onboarding.md §1).
 *
 * `system` marks the platform modules (auth, tenancy, entitlements): always on, never listed as a feature.
 * `core` marks the feature modules that are always on and cannot be disabled.
 */
final readonly class Manifest
{
    public const array ACTIONS = ['view', 'create', 'update', 'delete', 'approve', 'export', 'manage'];

    public const array WORKSPACE_TYPES = ['personal', 'business'];

    /** How much of the dashboard's width a widget takes. Also in /packages/contracts/schemas/capabilities.schema.json. */
    public const array WIDGET_SIZES = ['sm', 'md', 'lg', 'full'];

    /**
     * @param  list<string>  $requires
     * @param  list<string>  $workspaceTypes
     * @param  list<string>  $permissions
     * @param  list<string>  $ownerOnlyPermissions
     * @param  list<array{key: string, route: string, icon: string, order: int, permission: string|null}>  $nav
     * @param  list<array{key: string, size: string, permission: string|null}>  $widgets
     * @param  list<string>  $quickActions
     * @param  list<string>  $fields
     * @param  list<string>  $autoEnableOn
     * @param  list<string>  $suggestWhen
     * @param  class-string|null  $forecastContributor
     * @param  list<class-string>  $providers
     */
    public function __construct(
        public string $key,
        public string $path,
        public string $namespace,
        public array $requires = [],
        public array $workspaceTypes = self::WORKSPACE_TYPES,
        public bool $core = false,
        public bool $system = false,
        public array $permissions = [],
        public array $ownerOnlyPermissions = [],
        public array $nav = [],
        public array $widgets = [],
        public array $quickActions = [],
        public array $fields = [],
        public array $autoEnableOn = [],
        public array $suggestWhen = [],
        public ?string $forecastContributor = null,
        public array $providers = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data  the array a module.php returns
     */
    public static function fromArray(array $data, string $path, string $namespace): self
    {
        $key = $data['key'] ?? null;
        if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            throw new InvalidArgumentException("The manifest in [{$path}] needs a snake_case `key`.");
        }

        $known = ['key', 'requires', 'workspace_types', 'core', 'system', 'permissions', 'owner_only_permissions', 'nav',
            'widgets', 'quick_actions', 'fields', 'auto_enable_on', 'suggest_when', 'forecast_contributor', 'providers'];
        if (($unknown = array_diff(array_keys($data), $known)) !== []) {
            throw new InvalidArgumentException("Module [{$key}] has unknown manifest entries: ".implode(', ', $unknown).'.');
        }

        $permissions = self::strings($data, 'permissions', $key);
        foreach ($permissions as $permission) {
            if (preg_match('/^[a-z][a-z0-9_]*\.('.implode('|', self::ACTIONS).')$/', $permission) !== 1) {
                throw new InvalidArgumentException("Module [{$key}] declares the permission [{$permission}], which is not `<module>.<action>`.");
            }
        }
        $ownerOnly = self::strings($data, 'owner_only_permissions', $key);
        if (array_diff($ownerOnly, $permissions) !== []) {
            throw new InvalidArgumentException("Module [{$key}] lists owner-only permissions it does not declare.");
        }

        $workspaceTypes = array_key_exists('workspace_types', $data) ? self::strings($data, 'workspace_types', $key) : self::WORKSPACE_TYPES;
        if ($workspaceTypes === [] || array_diff($workspaceTypes, self::WORKSPACE_TYPES) !== []) {
            throw new InvalidArgumentException("Module [{$key}] has invalid `workspace_types`.");
        }

        $nav = [];
        foreach (self::rows($data, 'nav', $key) as $row) {
            if (! is_string($row['key'] ?? null) || ! is_string($row['route'] ?? null) || ! is_string($row['icon'] ?? null)) {
                throw new InvalidArgumentException("Module [{$key}] has a nav entry without `key`, `route` and `icon`.");
            }
            $nav[] = [
                'key' => $row['key'],
                'route' => $row['route'],
                'icon' => $row['icon'],
                'order' => is_int($row['order'] ?? null) ? $row['order'] : 100,
                'permission' => self::declared($row['permission'] ?? null, $permissions, $key),
            ];
        }

        $widgets = [];
        foreach (self::rows($data, 'widgets', $key) as $row) {
            if (! is_string($row['key'] ?? null) || ! in_array($row['size'] ?? null, self::WIDGET_SIZES, true)) {
                throw new InvalidArgumentException("Module [{$key}] has a widget without a `key` and a `size` of ".implode(', ', self::WIDGET_SIZES).'.');
            }
            $widgets[] = [
                'key' => $row['key'],
                'size' => $row['size'],
                'permission' => self::declared($row['permission'] ?? null, $permissions, $key),
            ];
        }

        $contributor = $data['forecast_contributor'] ?? null;
        if ($contributor !== null && ! (is_string($contributor) && class_exists($contributor))) {
            throw new InvalidArgumentException("Module [{$key}] names a forecast contributor that does not exist.");
        }

        $providers = self::strings($data, 'providers', $key);
        foreach ($providers as $provider) {
            if (! class_exists($provider)) {
                throw new InvalidArgumentException("Module [{$key}] names the provider [{$provider}], which does not exist.");
            }
        }

        return new self(
            key: $key,
            path: $path,
            namespace: $namespace,
            requires: self::strings($data, 'requires', $key),
            workspaceTypes: $workspaceTypes,
            core: ($data['core'] ?? false) === true,
            system: ($data['system'] ?? false) === true,
            permissions: $permissions,
            ownerOnlyPermissions: $ownerOnly,
            nav: $nav,
            widgets: $widgets,
            quickActions: self::strings($data, 'quick_actions', $key),
            fields: self::strings($data, 'fields', $key),
            autoEnableOn: self::strings($data, 'auto_enable_on', $key),
            suggestWhen: self::strings($data, 'suggest_when', $key),
            forecastContributor: $contributor,
            providers: $providers,
        );
    }

    /** Always on: platform modules and core feature modules. */
    public function alwaysOn(): bool
    {
        return $this->core || $this->system;
    }

    public function supports(string $workspaceType): bool
    {
        return in_array($workspaceType, $this->workspaceTypes, true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function strings(array $data, string $entry, string $key): array
    {
        $value = $data[$entry] ?? [];
        if (! is_array($value) || array_filter($value, fn ($item) => ! is_string($item) || $item === '') !== []) {
            throw new InvalidArgumentException("Module [{$key}]: `{$entry}` must be a list of strings.");
        }

        return array_values(array_unique($value));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function rows(array $data, string $entry, string $key): array
    {
        $value = $data[$entry] ?? [];
        if (! is_array($value) || array_filter($value, fn ($item) => ! is_array($item)) !== []) {
            throw new InvalidArgumentException("Module [{$key}]: `{$entry}` must be a list of arrays.");
        }

        return array_values($value);
    }

    /**
     * @param  list<string>  $permissions
     */
    private static function declared(mixed $permission, array $permissions, string $key): ?string
    {
        if ($permission === null) {
            return null;
        }
        if (! is_string($permission) || ! in_array($permission, $permissions, true)) {
            throw new InvalidArgumentException("Module [{$key}] uses a permission in `nav` or `widgets` that it does not declare.");
        }

        return $permission;
    }
}
