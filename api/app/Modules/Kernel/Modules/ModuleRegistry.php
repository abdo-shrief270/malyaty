<?php

namespace App\Modules\Kernel\Modules;

use InvalidArgumentException;

/**
 * Every module found under app/Modules, by key. Built once per process from the module.php files.
 */
final class ModuleRegistry
{
    /** @var array<string, Manifest> */
    private array $modules = [];

    private ?string $fingerprint = null;

    /**
     * @param  iterable<Manifest>  $manifests
     */
    public function __construct(iterable $manifests = [])
    {
        foreach ($manifests as $manifest) {
            if (isset($this->modules[$manifest->key])) {
                throw new InvalidArgumentException("Two modules use the key [{$manifest->key}].");
            }
            $this->modules[$manifest->key] = $manifest;
        }

        $owners = [];
        foreach ($this->modules as $manifest) {
            foreach ($manifest->requires as $required) {
                if (! isset($this->modules[$required])) {
                    throw new InvalidArgumentException("Module [{$manifest->key}] requires [{$required}], which does not exist.");
                }
            }
            foreach ($manifest->permissions as $permission) {
                if (isset($owners[$permission])) {
                    throw new InvalidArgumentException("The permission [{$permission}] is declared by [{$owners[$permission]}] and [{$manifest->key}].");
                }
                $owners[$permission] = $manifest->key;
            }
        }
        foreach ($this->modules as $manifest) {
            $this->requirementsOf($manifest->key);
        }
    }

    /** Reads every `<Folder>/module.php` directly under the given directory. */
    public static function discover(string $modulesPath, string $namespace = 'App\\Modules'): self
    {
        $manifests = [];
        foreach (glob($modulesPath.'/*/module.php') ?: [] as $file) {
            $data = require $file;
            if (! is_array($data)) {
                throw new InvalidArgumentException("[{$file}] must return the manifest array.");
            }
            $folder = dirname($file);
            $manifests[] = Manifest::fromArray($data, $folder, $namespace.'\\'.basename($folder));
        }

        return new self($manifests);
    }

    /**
     * @return array<string, Manifest>
     */
    public function all(): array
    {
        return $this->modules;
    }

    /**
     * Feature modules: everything a workspace can see on its features page.
     *
     * @return array<string, Manifest>
     */
    public function features(): array
    {
        return array_filter($this->modules, fn (Manifest $manifest) => ! $manifest->system);
    }

    /** Changes whenever a manifest changes, for caches of what is built from the manifests. */
    public function fingerprint(): string
    {
        return $this->fingerprint ??= hash('xxh128', serialize(array_map(fn (Manifest $manifest) => get_object_vars($manifest), $this->modules)));
    }

    public function has(string $key): bool
    {
        return isset($this->modules[$key]);
    }

    public function get(string $key): Manifest
    {
        return $this->modules[$key] ?? throw new InvalidArgumentException("Unknown module [{$key}].");
    }

    public function find(string $key): ?Manifest
    {
        return $this->modules[$key] ?? null;
    }

    /**
     * Every permission key, mapped to the module that declares it.
     *
     * @return array<string, string>
     */
    public function permissions(): array
    {
        $permissions = [];
        foreach ($this->modules as $manifest) {
            foreach ($manifest->permissions as $permission) {
                $permissions[$permission] = $manifest->key;
            }
        }

        return $permissions;
    }

    /**
     * Permissions only a workspace owner can hold.
     *
     * @return list<string>
     */
    public function ownerOnlyPermissions(): array
    {
        return array_merge(...array_values(array_map(fn (Manifest $manifest) => $manifest->ownerOnlyPermissions, $this->modules)));
    }

    /**
     * Everything the module needs, directly or through another module, nearest last.
     *
     * @return list<string>
     */
    public function requirementsOf(string $key): array
    {
        return $this->walk($key, []);
    }

    /**
     * The modules that need this one, directly or through another module.
     *
     * @return list<string>
     */
    public function dependantsOf(string $key): array
    {
        $dependants = [];
        foreach ($this->modules as $manifest) {
            if ($manifest->key !== $key && in_array($key, $this->requirementsOf($manifest->key), true)) {
                $dependants[] = $manifest->key;
            }
        }

        return $dependants;
    }

    /**
     * @param  list<string>  $trail
     * @return list<string>
     */
    private function walk(string $key, array $trail): array
    {
        if (in_array($key, $trail, true)) {
            throw new InvalidArgumentException('Modules require each other in a circle: '.implode(' > ', [...$trail, $key]).'.');
        }

        $requirements = [];
        foreach ($this->get($key)->requires as $required) {
            $requirements = [...$requirements, ...$this->walk($required, [...$trail, $key]), $required];
        }

        return array_values(array_unique($requirements));
    }
}
