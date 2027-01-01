<?php

namespace App\Modules\Entitlements\Support;

use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;

/**
 * Remembers the built capabilities per member and workspace (docs/04-modules-and-onboarding.md §3). A change replaces
 * a stamp instead of hunting for keys: the workspace's stamp when its modules or its plan change, the member's when
 * their UI preferences change. Whatever else the answer is built from (the member's permission keys, the plan as
 * it is now, the pauses, the manifests of this release) is part of the key, so those changes need no stamp.
 */
final class CapabilitiesCache
{
    private const int HOURS = 6;

    public function __construct(private readonly Cache $cache) {}

    /**
     * @param  list<string>  $builtFrom  what the answer depends on besides the workspace's and the member's stamps
     * @param  Closure(): array<string, mixed>  $build
     * @return array<string, mixed>
     */
    public function remember(string $workspaceId, string $userId, array $builtFrom, Closure $build): array
    {
        $key = implode(':', [
            'capabilities',
            $workspaceId,
            $this->stamp($this->workspaceKey($workspaceId)),
            $userId,
            $this->stamp($this->userKey($workspaceId, $userId)),
            hash('xxh128', implode('|', $builtFrom)),
        ]);

        $cached = $this->cache->get($key);
        if (is_array($cached)) {
            /** @var array<string, mixed> $cached */
            return $cached;
        }

        $built = $build();
        $this->cache->put($key, $built, now()->addHours(self::HOURS));

        return $built;
    }

    /** The workspace's modules or plan changed: every member's capabilities are built again. */
    public function forgetWorkspace(string $workspaceId): void
    {
        $this->bump($this->workspaceKey($workspaceId));
    }

    /** One member's UI preferences changed. */
    public function forgetUser(string $workspaceId, string $userId): void
    {
        $this->bump($this->userKey($workspaceId, $userId));
    }

    private function stamp(string $key): string
    {
        $stamp = $this->cache->get($key);

        return is_string($stamp) ? $stamp : '0';
    }

    /** A new random stamp, so two changes at the same moment cannot end on the stamp that was there before. */
    private function bump(string $key): void
    {
        $this->cache->forever($key, Str::lower((string) Str::ulid()));
    }

    private function workspaceKey(string $workspaceId): string
    {
        return "capabilities-stamp:{$workspaceId}";
    }

    private function userKey(string $workspaceId, string $userId): string
    {
        return "capabilities-stamp:{$workspaceId}:{$userId}";
    }
}
