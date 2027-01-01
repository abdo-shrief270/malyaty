<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Kernel\Money\Money;

/**
 * What a month was planned to cost and what was spent of it, as the member sees it, in words Claude can read. For the chat and
 * for a look at a month. It never leaves Claude something to subtract.
 */
final class MonthBudgets
{
    /** A project has a page of its own in the API, so only so many are asked for their name. */
    private const int NAMED_PROJECTS = 20;

    /**
     * @param  string|null  $month  the present one when left out
     * @param  bool  $withIds  for who may change something with them. Without, only what is about the month itself: not what a project has for all its days
     * @param  list<string>  $without  categories that are not named. Their money stays in what the month came to
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    public static function of(InnerApi $api, ?string $month, bool $withIds, array $without = []): array
    {
        $status = $api->get('budgets/status', $month === null ? [] : ['month' => $month])['data'];
        $envelopes = $status['mode'] === 'envelope' ? $api->get('envelopes', ['month' => $status['month']])['data'] : null;
        $ids = fn (array $ids): array => $withIds ? $ids : [];

        $categories = $projects = [];
        $isWhole = true;
        foreach ($status['budgets'] as $one) {
            $budget = $one['budget'];
            $shown = [...$ids(['budget_id' => $budget['id']]), ...self::usage($one), ...($withIds ? ['rollover' => $budget['rollover'], 'alert_at' => $budget['alert_thresholds']] : [])];
            if ($budget['scope_type'] === 'category' && in_array($budget['scope_id'], $without, true)) {
                $isWhole = false;

                continue;
            }
            if ($budget['scope_type'] === 'category') {
                $categories[] = [...$ids(['category_id' => $budget['scope_id']]), 'name' => $budget['category']['name'] ?? null, ...$shown];
            } elseif ($withIds || $budget['period'] !== 'total') {
                $projects[] = ['name' => count($projects) < self::NAMED_PROJECTS ? self::project($budget, $api) : null, ...$shown,
                    ...($budget['period'] === 'total' ? ['for_all_days' => ['from' => $budget['starts_on'], 'to' => $budget['ends_on']]] : [])];
            }
        }
        foreach ($envelopes['envelopes'] ?? [] as $one) {
            if (in_array($one['category']['id'], $without, true)) {
                $isWhole = false;

                continue;
            }
            $categories[] = [...$ids(['category_id' => $one['category']['id']]), 'name' => $one['category']['name'], ...self::usage($one), ...($withIds ? ['rollover' => $one['rollover']] : [])];
        }

        return [
            'month' => $status['month'],
            'way' => $status['mode'],
            // The sum of all budgets, which would say what the one is that was left out.
            ...(! $isWhole || $status['total'] === null || $status['mode'] === 'percentage' ? [] : ['in_all' => self::usage($status['total'])]),
            ...(! $isWhole || $status['per_day'] === null ? [] : ['left_for_each_day' => $status['per_day']]),
            ...($envelopes === null ? [] : [
                'received' => $envelopes['income'], 'from_the_months_before' => $envelopes['from_before'], 'put_in_envelopes' => $envelopes['allotted'], 'still_to_share_out' => $envelopes['to_allot'],
                'spent_without_an_envelope' => $envelopes['without_envelope']['spent'],
            ]),
            'categories' => $categories,
            ...($status['percentage'] === null ? [] : ['parts_of_the_income' => self::parts($status, $without)]),
            'projects' => $projects,
        ];
    }

    /**
     * The project of a budget, or the car or other thing it is for. Null for one the member may not see.
     *
     * @param  array<string, mixed>  $budget
     */
    public static function project(array $budget, InnerApi $api): ?string
    {
        $path = ['project' => 'projects', 'cost_center' => 'cost-centers'][$budget['scope_type']] ?? null;
        if ($path === null) {
            return null;
        }
        try {
            return $api->get("{$path}/{$budget['scope_id']}")['data']['name'];
        } catch (Refusal $e) {
            return $e->isOutOfReach() || $e->status === 404 ? null : throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $usage
     * @return array<string, mixed>
     */
    private static function usage(array $usage): array
    {
        return [
            'planned' => $usage['amount'],
            ...($usage['carried_over']['amount'] === 0 ? [] : ['from_the_month_before' => $usage['carried_over']]),
            'spent' => $usage['spent'],
            ...self::rest($usage['left'], 'left', 'over_by'),
            ...($usage['percent'] === null ? [] : ['used' => $usage['percent'].'%']),
        ];
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  list<string>  $without
     * @return array<string, mixed>
     */
    private static function parts(array $status, array $without): array
    {
        $plan = $status['percentage'];
        $parts = ['income' => $status['income']];
        foreach ($plan['groups'] as $one) {
            $parts[$one['group']] = ['part' => $one['target_percent'].'%', 'planned' => $one['amount'], ...($one['group'] === 'savings'
                // More than planned is good here.
                ? ['put_aside_or_spent' => $one['spent'], ...self::rest($one['left'], 'still_to_go', 'more_than_planned')]
                : ['spent' => $one['spent'], ...self::rest($one['left'], 'left', 'over_by')])];
        }

        return [...$parts, 'spent_in_none_of_them' => $plan['without_group']['spent'],
            'categories_in_none_of_them' => array_values(array_filter(array_map(fn (array $one): ?array => $one['category'] === null || in_array($one['category']['id'], $without, true) ? null : ['name' => $one['category']['name']], $plan['without_group']['categories']))),
            'left_out_currencies' => $plan['unconverted_currencies']];
    }

    /**
     * @param  array{amount: int, currency: string}  $left
     * @return array<string, mixed>
     */
    private static function rest(array $left, string $there, string $over): array
    {
        return $left['amount'] < 0 ? [$over => Money::fromArray($left)->negated()->toArray()] : [$there => $left];
    }
}
