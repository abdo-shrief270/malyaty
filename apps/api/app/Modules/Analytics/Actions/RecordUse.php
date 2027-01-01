<?php

namespace App\Modules\Analytics\Actions;

use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Analytics\Support\Days;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Writes that somebody used the product, or a module of it, on a day. What was written is remembered in the cache, so a
 * day of work costs a query or two, and the unique key keeps the table right when the cache forgets. It counts people and
 * changes nothing of theirs, so it is not in the activity log.
 */
final class RecordUse
{
    /** Longer than an event can be late (StoreEventsRequest). */
    private const int REMEMBERED_DAYS = 4;

    /**
     * @param  list<array{name: string, workspace_id?: string|null, module?: string|null, day?: CarbonImmutable|null}>  $uses  `day` is the start of one, today without it
     */
    public function handle(string $userId, array $uses): void
    {
        $rows = [];
        foreach ($uses as $use) {
            $day = $use['day'] ?? Days::today();
            [$workspaceId, $module] = [$use['workspace_id'] ?? null, $use['module'] ?? null];
            $key = implode(':', [$use['name'], $userId, $workspaceId ?? '-', $module ?? '-', $day->toDateString()]);

            if (Cache::add(self::cacheKey($key), true, now()->addDays(self::REMEMBERED_DAYS))) {
                $rows[] = [
                    'id' => (new ProductEvent)->newUniqueId(),
                    'user_id' => $userId,
                    'workspace_id' => $workspaceId,
                    'name' => $use['name'],
                    'props' => json_encode((object) ($module === null ? [] : ['module' => $module]), JSON_THROW_ON_ERROR),
                    'occurred_at' => $day->utc(),
                    'once_key' => $key,
                ];
            }
        }

        if ($rows === []) {
            return;
        }

        try {
            ProductEvent::query()->toBase()->insertOrIgnore($rows);
        } catch (Throwable $e) {
            Cache::deleteMultiple(array_map(fn (array $row) => self::cacheKey($row['once_key']), $rows));

            throw $e;
        }
    }

    private static function cacheKey(string $key): string
    {
        return 'analytics:'.$key;
    }
}
