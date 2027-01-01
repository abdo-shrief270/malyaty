<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Assets;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

final class ListAssets extends ReadTool
{
    /** Each is a page of its own in the API. */
    private const int ROWS = 10;

    /** How many reminders of each, in the list. */
    private const int NEXT = 3;

    public function name(): string
    {
        return 'list_assets';
    }

    public function description(): string
    {
        return 'Cars, homes and other things with running costs: what each cost in a period, what it costs each month lately, and what is to be remembered next. `cost_of_all` is the sum. With `cost_center_id`, one of them with its cost by category, its fuel use, every reminder and its fuel and odometer `logs`.';
    }

    protected function module(): string
    {
        return 'cost_centers';
    }

    protected function permissions(): array
    {
        return ['cost_centers.view'];
    }

    protected function fields(): array
    {
        return [
            'cost_center_id' => self::text('Only this one, with everything about it.'),
            'from' => self::day('The first day of the costs, with `to`. This year when both are left out.'),
            'to' => self::day('The last day.'),
            'include_archived' => self::flag('Also those that are put away.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $period = $input->only('from', 'to');
        $id = $input->optionalId('cost_center_id');
        if ($id !== null) {
            return self::one($id, $period, $input, $api);
        }

        $answer = $api->get('cost-centers', ['limit' => self::ROWS, ...($input->flag('include_archived') === true ? [] : ['filter' => ['is_archived' => 'false']]), ...$input->only('cursor')]);
        $costs = [];
        foreach ($answer['data'] as $place => $one) {
            $summary = Assets::summary($one['id'], $period, $api);
            $answer['period'] = $summary['period'] ?? null;
            $costs[] = $summary['cost'] ?? null;
            $reminders = array_filter($summary['reminders'] ?? Assets::reminders($one['id'], $api), fn (array $reminder): bool => $reminder['state'] !== 'done');
            $answer['data'][$place] = [...$one, 'cost' => $summary['cost'] ?? null, 'average_per_month' => $summary['average_per_month'] ?? null,
                'reminders' => array_map(Assets::reminder(...), array_slice(array_values($reminders), 0, self::NEXT))];
        }
        // Only over all of them it is worth something.
        if (($answer['meta']['next_cursor'] ?? null) === null && ! $input->has('cursor') && $costs !== [] && ! in_array(null, $costs, true)) {
            $answer['cost_of_all'] = array_reduce($costs, fn (Money $sum, array $cost): Money => $sum->plus(Money::fromArray($cost)), Money::zero($costs[0]['currency']))->toArray();
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    private static function one(string $id, array $period, ToolInput $input, InnerApi $api): array
    {
        $summary = Assets::summary($id, $period, $api) ?? [];
        $logs = $api->get("cost-centers/{$id}/logs", ['limit' => 20, ...$input->only('cursor')]);

        return [
            'asset' => $summary['cost_center'] ?? $api->get("cost-centers/{$id}")['data'],
            ...array_intersect_key($summary, ['period' => true, 'cost' => true, 'average_per_month' => true, 'categories' => true, 'fuel' => true]),
            'reminders' => array_map(fn (array $one): array => ['id' => $one['id'], ...Assets::reminder($one), 'repeat_months' => $one['repeat_months'], 'repeat_km' => $one['repeat_distance'],
                'last_done_on' => $one['last_done_on'], 'last_done_at_km' => $one['last_done_odometer'], 'put_off_until' => $one['snoozed_until'], 'paid_by' => $one['scheduled_item']['title'] ?? null], array_values(Assets::reminders($id, $api))),
            'logs' => $logs['data'],
            'meta' => $logs['meta'],
        ];
    }
}
