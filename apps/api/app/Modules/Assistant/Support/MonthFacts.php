<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Carbon\CarbonImmutable;

/**
 * What Claude is shown of a month: the reports and lists of our own API, as the member sees them, cut down to what can be worth
 * a word. Everything that takes arithmetic is worked out here, because Claude may not. A part this member may not see, or whose
 * feature is off or paused, is left out.
 *
 * What somebody called something is under one of the keys of Figures::NAMES.
 */
final class MonthFacts
{
    /** How many months the trend has, with this one. */
    private const int MONTHS = 6;

    /** How many of a list. */
    private const int CATEGORIES = 12;

    private const int CHILDREN = 4;

    private const int ROWS = 12;

    /** How many pages of what was put aside for one goal. */
    private const int PAGES = 3;

    /** How far ahead what repeats is looked up. */
    private const int DAYS_AHEAD = 30;

    /** How near the odometer of a reminder is worth a word. */
    private const int KM_AHEAD = 1000;

    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /** Whether something was recorded in the month that the member can see. */
    public function exist(InnerApi $api, string $month): bool
    {
        [$first, $last] = self::days($month);
        $answer = $this->look($api, 'transactions', ['limit' => 1, 'filter' => ['status' => 'posted', 'occurred_on' => ['from' => $first->toDateString(), 'to' => $last->toDateString()]]]);

        return ($answer['data'] ?? []) !== [];
    }

    /** @return array<string, mixed> with amounts as the API answers them */
    public function of(InnerApi $api, string $month): array
    {
        [$first, $last] = self::days($month);
        $today = $this->rates->today();
        $isOver = $last->toDateString() < $today;

        $facts = [
            'month' => $month,
            'is_over' => $isOver,
            ...($isOver ? [] : ['today' => $today, 'days_left' => (int) CarbonImmutable::parse($today)->diffInDays($last)]),
            'base_currency' => $this->context->requireWorkspace()->baseCurrency(),
            'spending' => $this->byCategory($api, 'expense', $first, $last),
            'income' => $this->byCategory($api, 'income', $first, $last),
            'months' => $this->trend($api, $first, $last),
            'balances' => $this->balances($api, $first, $last),
            'budgets' => $this->budgets($api, $month),
            'goals' => $this->goals($api, $first, $last, $today),
            'net_worth' => $this->netWorth($api, $first, min($last->toDateString(), $today)),
        ];
        if ($month === substr($today, 0, 7)) {
            $facts['can_spend'] = $this->canSpend($api);
        }
        // These are about now, which says nothing about a month long ago.
        if ($first >= CarbonImmutable::parse($today)->startOfMonth()->subMonth()) {
            $facts += ['owed' => $this->owed($api, $today), 'coming_up' => $this->comingUp($api, $today), 'projects' => $this->projects($api)];
            $facts += ['credit_cards' => $this->creditCards($api, $today)];
        }
        $facts['cars_and_things'] = $this->assets($api, $first, $last, $today, $facts['spending']['compared_with'] ?? null);

        return $facts;
    }

    /**
     * Beside the month before, or the same days of it when this one is not over.
     *
     * @return array<string, mixed>|null
     */
    private function byCategory(InnerApi $api, string $type, CarbonImmutable $first, CarbonImmutable $last): ?array
    {
        $report = $this->look($api, 'reports/by-category', ['type' => $type, 'from' => $first->toDateString(), 'to' => $last->toDateString()])['data'] ?? null;
        if ($report === null) {
            return null;
        }
        $period = ['from' => $report['previous']['from'], 'to' => $report['previous']['to']];
        $zakat = $type === 'expense' ? self::zakatCategories() : [];
        $before = [];
        foreach (self::withoutZakat($this->look($api, 'reports/by-category', ['type' => $type, ...$period])['data']['categories'] ?? [], $zakat) as $entry) {
            $before[$entry['category']['id'] ?? ''] = $entry['amount'];
        }

        return [
            'total' => $report['total'],
            'compared_with' => $period,
            ...self::beside($report['total'], $report['previous']['total']),
            'by_category' => array_map(fn (array $entry): array => [
                ...($entry['category'] === null ? ['has_no_category' => true] : ['name' => $entry['category']['name']]),
                'amount' => $entry['amount'],
                'share' => (int) bcround(bcdiv((string) $entry['share'], '100', 2)).'%',
                ...self::beside($entry['amount'], $before[$entry['category']['id'] ?? ''] ?? null),
                'parts' => array_map(fn (array $child): array => ['name' => $child['category']['name'], 'amount' => $child['amount']], array_slice($entry['children'], 0, self::CHILDREN)),
            ], array_slice(self::withoutZakat($report['categories'], $zakat), 0, self::CATEGORIES)),
        ];
    }

    /**
     * Zakat is about faith, and nobody asked for a word about it here. It stays in the total, and is nowhere else: not by itself, and not
     * in the sum of what it is a part of.
     *
     * @param  list<array<string, mixed>>  $categories  from the report
     * @param  list<string>  $zakat
     * @return list<array<string, mixed>>
     */
    private static function withoutZakat(array $categories, array $zakat): array
    {
        $isZakat = fn (array $entry): bool => in_array($entry['category']['id'] ?? null, $zakat, true);
        $kept = [];
        foreach ($categories as $entry) {
            $parts = array_filter($entry['children'], $isZakat);
            foreach ($parts as $part) {
                $entry['amount'] = Money::fromArray($entry['amount'])->minus(Money::fromArray($part['amount']))->toArray();
                $entry['share'] -= $part['share'];
            }
            if (! $isZakat($entry) && ($parts === [] || $entry['amount']['amount'] !== 0)) {
                $kept[] = [...$entry, 'children' => array_values(array_diff_key($entry['children'], $parts))];
            }
        }

        usort($kept, fn (array $one, array $other): int => $other['amount']['amount'] <=> $one['amount']['amount']);

        return $kept;
    }

    /**
     * The category zakat is paid in, and the one that waits to become it: who never switched zakat on has that one, and it means the same.
     * Not by our API, which tells neither of them to everybody.
     *
     * @param  bool  $withParents  where the sum of what they are a part of would say how much it is
     * @return list<string>
     */
    private static function zakatCategories(bool $withParents = false): array
    {
        $own = Category::query()->where('system_key', 'zakat_paid')->orWhere('default_key', 'zakat')->get(['id', 'parent_id']);

        return array_values([...$own->pluck('id')->all(), ...Category::query()->whereIn('parent_id', $own->pluck('id'))->pluck('id')->all(), ...$withParents ? $own->pluck('parent_id')->filter()->all() : []]);
    }

    /**
     * At the end of the month, or now, beside the end of the month before. Only for who sees all that is in it, and only whole.
     *
     * @return array<string, mixed>|null
     */
    private function netWorth(InnerApi $api, CarbonImmutable $first, string $until): ?array
    {
        if (array_any(['accounts', 'dues', 'scheduled'], fn (string $part): bool => ! $this->context->can($part.'.view'))) {
            return null;
        }
        $now = $this->netWorthOn($api, $until);
        if ($now === null) {
            return null;
        }
        $before = $this->netWorthOn($api, $first->subDay()->toDateString());

        return [
            'at_the_end_or_now' => $now['net'], 'owned' => $now['assets'], 'owed' => $now['liabilities'],
            ...($before === null ? [] : ['at_the_end_of_the_month_before' => $before['net'], 'difference' => Money::fromArray($now['net'])->minus(Money::fromArray($before['net']))->toArray()]),
        ];
    }

    /** @return array<string, mixed>|null null when a rate or a price is missing, or nothing was there yet */
    private function netWorthOn(InnerApi $api, string $day): ?array
    {
        $answer = $this->look($api, 'net-worth/history', ['months' => 1, 'until' => $day]);
        $point = $answer === null ? null : array_last($answer['data']);

        return $point === null || $answer['meta']['missing_currencies'] !== [] || $answer['meta']['without_price'] !== [] || ($point['assets']['amount'] === 0 && $point['liabilities']['amount'] === 0) ? null : $point;
    }

    /**
     * What it was before and by how much it changed. Nothing when there was nothing: the member may not have been here yet.
     *
     * @param  array{amount: int, currency: string}  $now
     * @param  array{amount: int, currency: string}|null  $before
     * @return array<string, mixed>
     */
    private static function beside(array $now, ?array $before): array
    {
        if ($before === null || $before['amount'] <= 0) {
            return [];
        }
        $change = (int) bcround(bcdiv(bcmul(bcsub((string) $now['amount'], (string) $before['amount']), '100'), (string) $before['amount'], 2));

        return ['before' => $before, 'change' => ($change > 0 ? '+' : '').$change.'%'];
    }

    /** @return list<array<string, mixed>>|null */
    private function trend(InnerApi $api, CarbonImmutable $first, CarbonImmutable $last): ?array
    {
        /** @var list<array<string, mixed>>|null $buckets */
        $buckets = $this->look($api, 'reports/trend', ['interval' => 'month', 'from' => $first->subMonths(self::MONTHS - 1)->toDateString(), 'to' => $last->toDateString()])['data']['buckets'] ?? null;
        if ($buckets === null) {
            return null;
        }

        // From the first month that has something.
        return array_values(collect($buckets)->skipUntil(fn (array $one): bool => $one['income']['amount'] !== 0 || $one['expense']['amount'] !== 0)
            ->map(fn (array $one): array => ['month' => substr($one['from'], 0, 7), 'income' => $one['income'], 'spending' => $one['expense'], 'left' => $one['net']])->all());
    }

    /** @return array<string, mixed>|null */
    private function balances(InnerApi $api, CarbonImmutable $first, CarbonImmutable $last): ?array
    {
        $flow = $this->look($api, 'reports/cash-flow', ['interval' => 'month', 'from' => $first->toDateString(), 'to' => $last->toDateString()])['data'] ?? null;

        return $flow === null ? null : [
            'all_accounts_at_the_start' => $flow['totals']['start_balance'],
            'all_accounts_at_the_end_or_now' => $flow['totals']['end_balance'],
            'left_out_currencies' => $flow['missing_currencies'],
        ];
    }

    /** @return array<string, mixed>|null */
    private function owed(InnerApi $api, string $today): ?array
    {
        $open = ['status' => 'open,partial'];
        $dues = $this->look($api, 'dues', ['limit' => self::ROWS, 'sort' => 'due_on', 'filter' => $open]);
        $late = $this->look($api, 'dues', ['limit' => 1, 'filter' => [...$open, 'overdue' => '1']]);
        if ($dues === null || $late === null || $dues['data'] === []) {
            return null;
        }

        return [
            'to_the_user' => ['total' => $dues['meta']['totals']['receivable']['remaining'], 'late' => $late['meta']['totals']['receivable']['remaining']],
            'by_the_user' => ['total' => $dues['meta']['totals']['payable']['remaining'], 'late' => $late['meta']['totals']['payable']['remaining']],
            'left_out_currencies' => $dues['meta']['totals']['unconverted_currencies'],
            'next' => array_map(fn (array $due): array => [
                'owed' => $due['direction'] === 'receivable' ? 'to_the_user' : 'by_the_user',
                'contact' => $due['contact']['name'], 'title' => $due['title'], 'amount' => $due['remaining'], 'due_on' => $due['due_on'],
                // No income and no spending when it is paid.
                ...(in_array($due['kind'], ['loan', 'shared_expense'], true) ? ['kind' => $due['kind']] : []),
                ...($due['is_overdue'] ? ['days_late' => (int) CarbonImmutable::parse($due['due_on'])->diffInDays($today)] : []),
            ], $dues['data']),
        ];
    }

    /** @return list<array<string, mixed>>|null what repeats, on its days that are late or near */
    private function comingUp(InnerApi $api, string $today): ?array
    {
        $days = $this->look($api, 'scheduled-occurrences', ['limit' => self::ROWS, 'filter' => [
            'status' => 'open', 'due_on' => ['to' => CarbonImmutable::parse($today)->addDays(self::DAYS_AHEAD)->toDateString()],
        ]]);

        return $days === null ? null : array_map(fn (array $day): array => [
            'title' => $day['item']['title'], 'direction' => $day['direction'], 'amount' => $day['amount'], 'due_on' => $day['due_on'],
            ...($day['due_on'] < $today ? ['is_late' => true] : []),
            ...($day['item']['amount_is_estimate'] ? ['amount_is_estimate' => true] : []),
            // Neither spending nor income, apart from the interest of a loan.
            ...(in_array($day['item']['kind'], ['loan', 'gameya'], true) ? ['kind' => $day['item']['kind']] : []),
        ], array_values($days['data']));
    }

    /** @return list<array<string, mixed>>|null those with something to pay of the last statement */
    private function creditCards(InnerApi $api, string $today): ?array
    {
        $cards = array_filter($this->look($api, 'cards', [])['data'] ?? [], fn (array $card): bool => $card['to_pay'] !== null);

        return $cards === [] ? null : array_map(fn (array $card): array => [
            'name' => $card['account']['name'], 'to_pay' => $card['to_pay']['amount'], 'due_on' => $card['to_pay']['due_on'],
            ...($card['to_pay']['minimum']['amount'] === 0 ? [] : ['least' => $card['to_pay']['minimum']]),
            ...($card['to_pay']['due_on'] < $today ? ['is_late' => true] : []),
        ], array_slice(array_values($cards), 0, self::ROWS));
    }

    /** @return array<string, mixed>|null what can be spent from today until the next income */
    private function canSpend(InnerApi $api): ?array
    {
        $safe = $this->look($api, 'safe-to-spend', [])['data'] ?? null;
        // Without money in an account and without anything to pay there is nothing to say.
        if ($safe === null || ($safe['in_accounts']['amount'] === 0 && $safe['goes_out']['amount'] === 0)) {
            return null;
        }

        return [
            ...($safe['amount']['amount'] < 0 ? ['short_by' => Money::fromArray($safe['amount'])->absolute()->toArray()] : ['amount' => $safe['amount'], 'each_day' => $safe['per_day']]),
            'until' => $safe['until']['on'], 'days' => $safe['days'],
            ...($safe['until']['reason'] === 'income' ? ['next_income' => ['title' => $safe['until']['title']]] : ['is_until_the_end_of_the_month' => true]),
            'in_accounts_now' => $safe['in_accounts'], 'to_be_paid_until_then' => $safe['goes_out'], 'left_out_currencies' => $safe['missing_currencies'],
        ];
    }

    /** @return list<array<string, mixed>>|null */
    private function projects(InnerApi $api): ?array
    {
        $projects = $this->look($api, 'projects', ['limit' => self::ROWS, 'filter' => ['status' => 'active']]);

        return $projects === null ? null : array_map(fn (array $project): array => [
            'name' => $project['name'], 'contact' => $project['contact']['name'], 'ends_on' => $project['ends_on'], 'since_the_beginning' => $project['amounts'],
        ], array_values($projects['data']));
    }

    /**
     * What each car, home or other thing cost in the month, and what is to be done for it soon.
     *
     * @param  array{from: string, to: string}|null  $before  the days to compare with
     * @return list<array<string, mixed>>|null
     */
    private function assets(InnerApi $api, CarbonImmutable $first, CarbonImmutable $last, string $today, ?array $before): ?array
    {
        $isRecent = $first >= CarbonImmutable::parse($today)->startOfMonth()->subMonth();
        $isSoon = fn (array $one): bool => in_array($one['state'], ['due', 'late'], true)
            || ($one['state'] === 'coming' && (($one['days_left'] ?? PHP_INT_MAX) <= self::DAYS_AHEAD || ($one['distance_left'] ?? PHP_INT_MAX) <= self::KM_AHEAD));
        $facts = [];
        foreach ($this->look($api, 'cost-centers', ['limit' => self::ROWS])['data'] ?? [] as $asset) {
            $summary = Assets::summary($asset['id'], ['from' => $first->toDateString(), 'to' => $last->toDateString()], $api);
            // Those of one that was put away rest.
            $reminders = $isRecent && ! $asset['is_archived'] ? array_map(Assets::reminder(...), array_values(array_filter($summary['reminders'] ?? [], $isSoon))) : [];
            if ($summary !== null && ($summary['cost']['amount'] !== 0 || $reminders !== [])) {
                $facts[] = ['name' => $asset['name'], 'type' => $asset['type'], 'spent' => $summary['cost'],
                    ...($before === null ? [] : self::beside($summary['cost'], Assets::summary($asset['id'], $before, $api)['cost'] ?? null)),
                    ...($reminders === [] ? [] : ['reminders' => $reminders])];
            }
        }

        return $facts === [] ? null : $facts;
    }

    /** @return array<string, mixed>|null the plan of the month, with those closest to their end or beyond it first */
    private function budgets(InnerApi $api, string $month): ?array
    {
        try {
            $plan = MonthBudgets::of($api, $month, withIds: false, without: self::zakatCategories(withParents: true));
        } catch (Refusal $e) {
            return $e->isOutOfReach() ? null : throw $e;
        }
        foreach (['categories', 'projects'] as $list) {
            usort($plan[$list], fn (array $one, array $other): int => [isset($other['over_by']), (int) ($other['used'] ?? 0)] <=> [isset($one['over_by']), (int) ($one['used'] ?? 0)]);
            $plan[$list] = array_slice($plan[$list], 0, self::CATEGORIES);
        }
        unset($plan['month']);

        return $plan['way'] === 'none' && $plan['projects'] === [] ? null : $plan;
    }

    /** @return list<array<string, mixed>>|null */
    private function goals(InnerApi $api, CarbonImmutable $first, CarbonImmutable $last, string $today): ?array
    {
        $goals = $this->look($api, 'goals', ['limit' => self::ROWS])['data'] ?? null;
        if ($goals === null) {
            return null;
        }
        // How far they are is about now, as what is owed is.
        $isRecent = $first >= CarbonImmutable::parse($today)->startOfMonth()->subMonth();
        $facts = [];
        foreach ($goals as $goal) {
            $aside = $this->putAside($api, $goal, $first->toDateString(), $last->toDateString());
            $isShown = $isRecent && $goal['status'] !== 'archived';
            if ($isShown || ($aside !== null && ! $aside->isZero())) {
                $facts[] = ['name' => $goal['name'], ...($aside === null ? [] : ['put_aside' => $aside->toArray()]), ...($isShown ? ['today' => [
                    'target' => $goal['target'], 'saved' => $goal['saved'], 'still_to_save' => $goal['missing'], 'part_saved' => $goal['percent'].'%', 'is_reached' => $goal['status'] === 'reached',
                    'needed_on' => $goal['target_on'], 'needed_each_month' => $goal['suggested_monthly'],
                ]] : [])];
            }
        }

        return $facts === [] ? null : $facts;
    }

    /**
     * What was put aside for a goal between two days. Null when that is too long ago to be found.
     *
     * @param  array<string, mixed>  $goal
     */
    private function putAside(InnerApi $api, array $goal, string $from, string $to): ?Money
    {
        $sum = Money::zero($goal['target']['currency']);
        $cursor = null;
        for ($page = 0; $page < self::PAGES; $page++) {
            // The latest day first.
            $answer = $api->get("goals/{$goal['id']}/contributions", ['limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]);
            foreach ($answer['data'] as $one) {
                if ($one['contributed_on'] < $from) {
                    return $sum;
                }
                if ($one['counts'] && $one['contributed_on'] <= $to) {
                    $sum = $sum->plus(Money::fromArray($one['amount']));
                }
            }
            if (($cursor = $answer['meta']['next_cursor'] ?? null) === null) {
                return $sum;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null null for what this member may not see, or a feature that is off or paused
     */
    private function look(InnerApi $api, string $path, array $query): ?array
    {
        try {
            return $api->get($path, $query);
        } catch (Refusal $e) {
            return $e->isOutOfReach() ? null : throw $e;
        }
    }

    /** @return array{CarbonImmutable, CarbonImmutable} its first and its last day */
    private static function days(string $month): array
    {
        $first = CarbonImmutable::parse($month.'-01');

        return [$first, $first->endOfMonth()->startOfDay()];
    }
}
