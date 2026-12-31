<?php

namespace App\Modules\Kernel\Tenancy;

use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * The workspace this request or job works in, and what its user may do there (docs/01-architecture.md §2, §3).
 *
 * Binding also sets `app.workspace_id` on the database connection, which the row-level security policies read.
 * `withoutTenancy` is the only way to cross workspaces; it exists for the few platform paths that must (finding a
 * user's workspaces, accepting an invite, the super-admin) and is never called from a feature module.
 */
final class WorkspaceContext
{
    private ?string $workspaceId = null;

    private ?Workspace $workspace = null;

    private ?string $userId = null;

    private ?string $role = null;

    /** @var array<string, true> */
    private array $permissions = [];

    private int $bypassDepth = 0;

    /**
     * @param  Closure(): ConnectionInterface  $connection
     */
    public function __construct(private readonly Closure $connection) {}

    public function id(): ?string
    {
        return $this->workspaceId;
    }

    public function requireId(string $what = 'This operation'): string
    {
        return $this->workspaceId ?? throw new NoWorkspaceBound($what);
    }

    public function workspace(): ?Workspace
    {
        return $this->workspace;
    }

    public function requireWorkspace(): Workspace
    {
        return $this->workspace ?? throw new NoWorkspaceBound;
    }

    public function isBound(): bool
    {
        return $this->workspaceId !== null;
    }

    public function bind(Workspace $workspace): void
    {
        $this->workspace = $workspace;
        $this->bindId($workspace->workspaceId());
    }

    /** Binds by id alone, for callers that have no workspace object (tests, low-level jobs). */
    public function bindId(string $workspaceId): void
    {
        if ($this->workspace?->workspaceId() !== $workspaceId) {
            $this->workspace = null;
        }
        $this->workspaceId = $workspaceId;
        $this->forgetActor();
        $this->writeSetting('app.workspace_id', $workspaceId);
    }

    /**
     * Who is acting in the bound workspace and which permission keys their role gives them.
     *
     * @param  iterable<string>  $permissions
     */
    public function actingAs(string $userId, string $role, iterable $permissions): void
    {
        $this->requireId('Setting the acting member');
        $this->userId = $userId;
        $this->role = $role;
        $this->permissions = [];
        foreach ($permissions as $permission) {
            $this->permissions[$permission] = true;
        }
    }

    public function forget(): void
    {
        $bound = $this->workspaceId !== null;
        $this->workspaceId = null;
        $this->workspace = null;
        $this->forgetActor();
        if ($bound) {
            $this->writeSetting('app.workspace_id', '');
        }
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    /** The key of the acting member's role, e.g. `owner` or a custom role's key. For display, never for decisions. */
    public function role(): ?string
    {
        return $this->role;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return array_keys($this->permissions);
    }

    public function can(string $permission): bool
    {
        return isset($this->permissions[$permission]);
    }

    /** Stops with `403 forbidden` unless the acting member holds the permission key. */
    public function authorize(string $permission): void
    {
        if (! $this->can($permission)) {
            throw ApiException::forbidden();
        }
    }

    /**
     * Runs the callback inside another workspace, then restores what was bound before.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAs(Workspace|string $workspace, Closure $callback): mixed
    {
        $before = [$this->workspaceId, $this->workspace, $this->userId, $this->role, $this->permissions];

        return self::restoring(function () use ($workspace, $callback) {
            $workspace instanceof Workspace ? $this->bind($workspace) : $this->bindId($workspace);

            return $callback();
        }, function () use ($before): void {
            [$id, $this->workspace, $this->userId, $this->role, $this->permissions] = $before;
            $this->workspaceId = $id;
            $this->writeSetting('app.workspace_id', $id ?? '');
        });
    }

    /**
     * Runs the callback with the workspace scope and row-level security switched off.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withoutTenancy(Closure $callback): mixed
    {
        return self::restoring(function () use ($callback) {
            if ($this->bypassDepth++ === 0) {
                $this->writeSetting('app.tenancy_bypass', 'on');
            }

            return $callback();
        }, function (): void {
            if (--$this->bypassDepth === 0) {
                $this->writeSetting('app.tenancy_bypass', '');
            }
        });
    }

    public function bypassing(): bool
    {
        return $this->bypassDepth > 0;
    }

    /**
     * Runs the callback and restores afterwards, whatever happens. When both fail the first error is the one to see:
     * after a database error inside a transaction every further statement is refused (25P02), the one that restores the
     * setting too. The rollback that has to follow takes the setting back by itself.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  Closure(): void  $restore  puts back what is in memory before it asks the database
     * @return T
     */
    private static function restoring(Closure $callback, Closure $restore): mixed
    {
        try {
            $result = $callback();
        } catch (Throwable $e) {
            try {
                $restore();
            } catch (Throwable) {
            }

            throw $e;
        }
        $restore();

        return $result;
    }

    private function forgetActor(): void
    {
        $this->userId = null;
        $this->role = null;
        $this->permissions = [];
    }

    private function writeSetting(string $name, string $value): void
    {
        ($this->connection)()->statement('select set_config(?, ?, false)', [$name, $value]);
    }
}
