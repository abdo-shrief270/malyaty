<?php

namespace App\Modules\Assistant\Support;

/** Cars, homes and other things with running costs, from CostCenters of the API, as Claude reads them: in the chat and in a look at a month. */
final class Assets
{
    /** How many pages of logs are looked through for one. */
    private const int PAGES = 10;

    /**
     * What one cost in a period, for what, and what its fuel comes to. Null for who may not see transactions.
     *
     * @param  array<string, mixed>  $period  `from` and `to`, or nothing for this year
     * @return array<string, mixed>|null
     */
    public static function summary(string $id, array $period, InnerApi $api): ?array
    {
        try {
            return $api->get("cost-centers/{$id}/summary", $period)['data'];
        } catch (Refusal $e) {
            return $e->status === 403 ? null : throw $e;
        }
    }

    /** @return array<string, array<string, mixed>> those of one, by id, the nearest first */
    public static function reminders(string $id, InnerApi $api): array
    {
        return array_column($api->get("cost-centers/{$id}/reminders")['data'], null, 'id');
    }

    /**
     * One fuel or odometer entry. There is no route for a single one.
     *
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    public static function log(string $id, string $logId, InnerApi $api): array
    {
        $cursor = null;
        for ($page = 0; $page < self::PAGES; $page++) {
            $answer = $api->get("cost-centers/{$id}/logs", ['limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]);
            foreach ($answer['data'] as $log) {
                if ($log['id'] === $logId) {
                    return $log;
                }
            }
            if (($cursor = $answer['meta']['next_cursor'] ?? null) === null) {
                break;
            }
        }

        throw Refusal::input('There is no such entry for this one. `list_assets` with `cost_center_id` has its `logs`.');
    }

    /**
     * A reminder in words that leave nothing to subtract.
     *
     * @param  array<string, mixed>  $reminder
     * @return array<string, mixed>
     */
    public static function reminder(array $reminder): array
    {
        $ahead = fn (?int $left, string $there, string $over): array => $left === null ? [] : ($left < 0 ? [$over => -$left] : [$there => $left]);

        return [
            'title' => $reminder['title'], 'state' => $reminder['state'],
            'due_on' => $reminder['due_on'], ...$ahead($reminder['days_left'], 'days_left', 'days_late'),
            'due_at_km' => $reminder['due_odometer'], ...$ahead($reminder['distance_left'], 'km_left', 'km_late'),
            'may_cost' => $reminder['amount'],
        ];
    }
}
