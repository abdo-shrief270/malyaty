<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\MonthBudgets;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

/**
 * The plan of a month: how the workspace plans, the parts of the income, and amounts for categories and projects. One tool,
 * because the first limit or envelope also begins the way of planning it belongs to, and that is one tap.
 */
final class SaveBudgets extends WriteTool
{
    private const string LIMITS = 'category_limit';

    private const string ENVELOPES = 'envelope';

    private const string PARTS = 'percentage';

    private const array GROUPS = ['needs', 'wants', 'savings'];

    public function name(): string
    {
        return 'save_budgets';
    }

    public function description(): string
    {
        return 'Prepares what the user plans to spend: amounts for categories or projects, the parts of the income, or another way to plan. An amount for a category is its limit for every month from now on in the way `category_limit`, and what goes in its envelope in one month in the way `envelope`. When there is no plan yet, an amount for a category begins `category_limit` unless `way` says otherwise. To move money between two envelopes, `take` from one and `add` to the other. To take a limit away use `delete_record`.';
    }

    protected function module(): string
    {
        return 'budgets';
    }

    protected function permissions(): array
    {
        return ['budgets.create', 'budgets.update', 'budgets.manage'];
    }

    protected function fields(): array
    {
        return [
            'way' => self::choice([self::LIMITS, self::ENVELOPES, self::PARTS, 'none'], 'How everybody in the workspace plans from this month on. Only when the user wants another way than now.'),
            'needs' => ['type' => 'integer', 'description' => 'For `percentage`: whole percent of the income. The three add up to 100. Those left out stay.'],
            'wants' => ['type' => 'integer'],
            'savings' => ['type' => 'integer'],
            'month' => self::text('Only for envelopes: the month, as YYYY-MM. This month when left out.'),
            'budgets' => ['type' => 'array', 'maxItems' => 30, 'description' => 'Only those that are new or change, all in one call.', 'items' => ['type' => 'object', 'properties' => [
                'category_id' => self::text('An expense category.'),
                'project_id' => self::text('For a new limit of a project.'),
                'budget_id' => self::text('From `list_budgets`, to change the limit of a project.'),
                'amount' => self::amount('The whole amount, in the base currency. Empty takes back what was put in the envelope this month.'),
                'add' => self::amount('How much more than now, in the place of `amount`.'),
                'take' => self::amount('How much less than now, in the place of `amount`.'),
                'rollover' => self::flag('True when what is left at the end of a month stays for the next one.'),
                'alert_at' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'For a limit: at which percents of it to say so, such as [80, 100]. Only when the user says it.'],
                'starts_on' => self::day('For a project with one amount for a number of days, and not for each month: the first of them.'),
                'ends_on' => self::day('The last of them.'),
            ]]],
        ];
    }

    public function settle(array $input, string $today): array
    {
        return ['month' => substr($today, 0, 7), ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        self::holdPlan();
        $items = $this->items($input);
        $before = $api->get('budgets/status')['data'];
        $was = $before['mode'];
        $targets = $this->targets($input, $before);
        $way = $this->way($input, $was, $targets !== [], array_any($items, fn (ToolInput $item) => $item->has('category_id')));
        $now = $before;
        if ($way !== $was || $targets !== []) {
            if ($way === self::PARTS && $targets === []) {
                throw Refusal::input('Pass `needs`, `wants` and `savings` too: whole percents that add up to 100. 50, 30 and 20 is usual.');
            }
            $api->ask('PUT', 'workspace/budget-mode', ['mode' => $way, ...($targets === [] ? [] : ['targets' => $targets])]);
            $now = $api->get('budgets/status')['data'];
        }

        $changes = $this->change($items, $now, $way, $input, $api);
        $lines = $changes['lines'];
        $isNewWay = $way !== $was;
        if (! $isNewWay && array_any($lines, fn (array $line) => $line['before'] === $line['after'])) {
            throw Refusal::input('Nothing would change for one of the `budgets`: it is like that already. Leave it out.');
        }

        $hasEnvelopes = $changes['envelopes'] !== null;
        $title = match (true) {
            $isNewWay || $lines === [] => 'plan',
            $hasEnvelopes => 'envelopes',
            default => 'limits',
        };
        $card = Card::of($title, 'gauge')->change('planning', $was, $way, 'choice');
        [$oldParts, $newParts] = [self::parts($before), self::parts($now)];
        foreach ($newParts as $group => $percent) {
            $card->change($group, isset($oldParts[$group]) ? "{$oldParts[$group]}%" : null, "{$percent}%");
        }
        if ($hasEnvelopes) {
            $card->row('month', $input->text('month'), 'month');
        }
        foreach ($lines as $line) {
            self::describe($card, $line);
        }
        if ($hasEnvelopes) {
            $card->change('to_share', $isNewWay ? null : $changes['envelopes'][0], $changes['envelopes'][1], 'money');
        }
        if ($isNewWay) {
            $this->describeReturn($card, $items, $now, $way, $hasEnvelopes ? $input->text('month') : null, $api);
        }
        if (! $card->hasRows()) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }
        if (! $isNewWay) {
            // The note says so of another way to plan.
            $card->row('visibility', 'everyone', 'choice');
        }

        $isForMonths = $lines === [] || in_array('month_limit', array_column($lines, 'label'), true);
        $note = match (true) {
            $isNewWay => $way === 'none' ? 'plan_stopped' : 'plan_changed',
            $hasEnvelopes && $changes['envelopes'][1]['amount'] < 0 => 'too_much_shared',
            ! $hasEnvelopes && $isForMonths => 'plan_from_now',
            default => 'plan_only',
        };
        $names = implode(' + ', array_unique(array_filter(array_column($lines, 'name'))));

        return $card->for($names === '' ? null : $names)->amount(count($lines) === 1 ? $lines[0]['after']['amount'] ?? null : null)
            ->links('budget', array_first(array_filter(array_column($lines, 'budget_id'))))->note($note);
    }

    /** @return list<ToolInput> */
    private function items(ToolInput $input): array
    {
        $items = array_map(fn (mixed $one) => new ToolInput(is_array($one) ? $one : []), is_array($input->values['budgets'] ?? null) ? array_values($input->values['budgets']) : []);
        if (count($items) > 30) {
            throw Refusal::input('At most 30 `budgets` in one call.');
        }
        $keys = array_map(function (ToolInput $item): string {
            $ids = array_filter(array_map($item->optionalId(...), ['category_id', 'project_id', 'budget_id']));

            return count($ids) === 1 ? (string) array_first($ids) : throw Refusal::input('Each of `budgets` needs one of `category_id`, `project_id` and `budget_id`.');
        }, $items);

        return array_unique($keys) === $keys ? $items : throw Refusal::input('One of `budgets` is there twice. Put each in once.');
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed> empty when none was passed
     */
    private function targets(ToolInput $input, array $status): array
    {
        $passed = $input->only(...self::GROUPS);

        return $passed === [] ? [] : [...self::parts($status), ...$passed];
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, int> the percents by group, for who plans by them
     */
    private static function parts(array $status): array
    {
        return array_column($status['percentage']['groups'] ?? [], 'target_percent', 'group');
    }

    /** What was passed, or what the rest of it can only mean. A plan that is there is never left by accident. */
    private function way(ToolInput $input, string $was, bool $hasTargets, bool $hasCategories): string
    {
        $way = $input->text('way') ?? match (true) {
            $was !== 'none' => $was,
            $hasTargets => self::PARTS,
            $hasCategories => self::LIMITS,
            default => $was,
        };
        if (($hasTargets && $way !== self::PARTS) || ($hasCategories && ! in_array($way, [self::LIMITS, self::ENVELOPES], true))) {
            throw Refusal::input("This belongs to another way to plan than `{$way}`. Ask the user whether everybody should plan that way from now on, and pass it as `way` then.");
        }

        return $way;
    }

    /**
     * @param  list<ToolInput>  $items
     * @param  array<string, mixed>  $status  as it is once the way is changed
     * @return array{lines: list<array<string, mixed>>, envelopes: array{array{amount: int, currency: string}, array{amount: int, currency: string}}|null} with what can be shared out, before and after
     */
    private function change(array $items, array $status, string $way, ToolInput $input, InnerApi $api): array
    {
        $currency = $status['income']['currency'];
        $isEnvelope = fn (ToolInput $item): bool => $way === self::ENVELOPES && $item->has('category_id');
        $limits = array_column(array_column(array_filter($status['budgets'], fn (array $one) => $one['budget']['scope_type'] === 'category'), 'budget'), null, 'scope_id');

        // Categories before projects and each by its id, as the lock order of Budgets wants it. The card keeps the order of the user.
        $envelopes = array_filter($items, $isEnvelope);
        [$lines, $shared] = $envelopes === [] ? [[], null] : $this->fill($envelopes, (string) $input->text('month'), $currency, $api);
        $rest = array_diff_key($items, $envelopes);
        uasort($rest, fn (ToolInput $one, ToolInput $other): int => [$other->has('category_id'), $one->text('category_id'), $one->text('project_id')] <=> [$one->has('category_id'), $other->text('category_id'), $other->text('project_id')]);
        foreach ($rest as $index => $item) {
            $lines[$index] = $this->limit($item, $limits, $currency, $api);
        }
        ksort($lines);

        return ['lines' => array_values($lines), 'envelopes' => $shared];
    }

    /**
     * @param  array<string, array<string, mixed>>  $limits  the budgets of categories there are, by category
     * @return array<string, mixed>
     */
    private function limit(ToolInput $item, array $limits, string $currency, InnerApi $api): array
    {
        if (($item->values['amount'] ?? null) === '') {
            throw Refusal::input('Only an envelope can be emptied. Take a limit away with `delete_record`.');
        }
        $id = $item->optionalId('budget_id');
        $old = match (true) {
            $id !== null => $api->get("budgets/{$id}")['data'],
            $item->has('category_id') => $limits[$item->id('category_id')] ?? null,
            default => null,
        };
        $fields = $item->only('starts_on', 'ends_on', 'alert_at');
        if (isset($fields['alert_at'])) {
            $fields['alert_thresholds'] = is_array($fields['alert_at']) ? array_values($fields['alert_at']) : [];
            unset($fields['alert_at']);
        }
        if ($item->flag('rollover') !== null) {
            $fields['rollover'] = $item->flag('rollover');
        }
        $amount = self::amountOf($item, $old['amount'] ?? null, $currency);
        if ($amount !== null) {
            $fields['amount'] = $amount;
        }
        if ($old === null) {
            $type = $item->has('category_id') ? 'category' : 'project';
            $fields += ['scope_type' => $type, 'scope_id' => $item->id("{$type}_id"), 'period' => $item->has('starts_on') || $item->has('ends_on') ? 'total' : 'monthly'];
        }
        $new = $api->ask($old === null ? 'POST' : 'PATCH', $old === null ? 'budgets' : "budgets/{$old['id']}", $fields)['data'];
        $state = fn (array $budget): array => ['amount' => $budget['amount'], 'rollover' => $budget['rollover'], 'alert_at' => $budget['alert_thresholds'],
            ...($budget['period'] === 'total' ? ['starts_on' => $budget['starts_on'], 'ends_on' => $budget['ends_on']] : [])];

        return [
            'type' => $new['category'] === null ? 'project' : 'category', 'name' => $new['category']['name'] ?? MonthBudgets::project($new, $api), 'budget_id' => $new['id'],
            'label' => $new['period'] === 'total' ? 'total_limit' : 'month_limit', 'before' => $old === null ? null : $state($old), 'after' => $state($new), 'says_alerts' => isset($fields['alert_thresholds']),
        ];
    }

    /**
     * @param  array<int, ToolInput>  $items
     * @return array{array<int, array<string, mixed>>, array{array{amount: int, currency: string}, array{amount: int, currency: string}}}
     */
    private function fill(array $items, string $month, string $currency, InnerApi $api): array
    {
        $path = 'envelopes?'.http_build_query(['month' => $month]);
        $before = $api->get($path)['data'];
        $byCategory = fn (array $answer): array => array_combine(array_map(fn (array $one): string => $one['category']['id'], $answer['envelopes']), $answer['envelopes']);
        $known = $byCategory($before);

        $rows = [];
        foreach ($items as $item) {
            $id = $item->id('category_id');
            $takesBack = ($item->values['amount'] ?? null) === '';
            $amount = $takesBack ? null : self::amountOf($item, $known[$id]['amount'] ?? Money::zero($currency)->toArray(), $currency) ?? $known[$id]['amount'] ?? null;
            if ($amount === null && ! $takesBack) {
                throw Refusal::input('A new envelope needs an `amount`.');
            }
            $rows[] = ['category_id' => $id, 'amount' => $amount, ...($item->flag('rollover') === null ? [] : ['rollover' => $item->flag('rollover')])];
        }
        $after = $api->ask('PUT', $path, ['envelopes' => $rows])['data'];
        $filled = $byCategory($after);
        $state = fn (?array $envelope): ?array => $envelope === null ? null : ['amount' => $envelope['amount'], 'rollover' => $envelope['rollover']];

        return [array_map(function (ToolInput $item) use ($known, $filled, $state): array {
            $id = $item->id('category_id');

            return ['type' => 'category', 'name' => ($filled[$id] ?? $known[$id] ?? throw Refusal::input('One of the envelopes is not there.'))['category']['name'],
                'budget_id' => null, 'label' => 'in_envelope', 'before' => $state($known[$id] ?? null), 'after' => $state($filled[$id] ?? null), 'says_alerts' => false];
        }, $items), [$before['to_allot'], $after['to_allot']]];
    }

    /**
     * What was passed, or more or less than there is: Claude adds nothing up.
     *
     * @param  array{amount: int, currency: string}|null  $now
     */
    private static function amountOf(ToolInput $item, ?array $now, string $currency): ?Money
    {
        if (! $item->has('add') && ! $item->has('take')) {
            return $item->has('amount') ? $item->money('amount', $currency) : null;
        }
        if ($now === null) {
            throw Refusal::input('There is nothing to add to or to take from yet: pass `amount`.');
        }
        if ($item->has('amount') || ($item->has('add') && $item->has('take'))) {
            throw Refusal::input('Pass only one of `amount`, `add` and `take`.');
        }
        $old = Money::fromArray($now);
        $new = $item->has('add') ? $old->plus($item->money('add', $currency)) : $old->minus($item->money('take', $currency));

        return $new->isNegative() ? throw Refusal::input('That is more than what was put in for this month. What came from the month before stays where it is.') : $new;
    }

    /** @param  array<string, mixed>  $line */
    private static function describe(Card $card, array $line): void
    {
        // The name stands there also when it stays the same: the lines under it belong to it.
        $card->row($line['type'], $line['name']);
        [$before, $after] = [$line['before'], $line['after']];
        if ($before === $after) {
            $card->row($line['label'], $after['amount'], 'money');

            return;
        }
        $yes = fn (?array $state): ?string => $state === null ? null : ($state['rollover'] ? 'yes' : 'no');
        $percents = fn (?array $state): string => implode(', ', array_map(fn (int $percent): string => "{$percent}%", $state['alert_at'] ?? []));
        $card->change($line['label'], $before['amount'] ?? null, $after['amount'] ?? null, 'money')
            ->change('begins_on', $before['starts_on'] ?? null, $after['starts_on'] ?? null, 'date')
            ->change('ends_on', $before['ends_on'] ?? null, $after['ends_on'] ?? null, 'date');
        if ($before !== null && $after !== null) {
            $card->change('carries_over', $yes($before), $yes($after), 'choice')->change('alert_at', $percents($before), $percents($after));
        } else {
            $card->row('carries_over', ($after['rollover'] ?? false) ? 'yes' : null, 'choice')->row('alert_at', $line['says_alerts'] ? $percents($after) : null);
        }
    }

    /**
     * What was planned this way before holds again with it.
     *
     * @param  list<ToolInput>  $items
     * @param  array<string, mixed>  $status
     * @param  string|null  $filled  the month whose envelopes are on the card already
     */
    private function describeReturn(Card $card, array $items, array $status, string $way, ?string $filled, InnerApi $api): void
    {
        // Envelopes come back with the money of this month, also the one of a category that is filled for a later month.
        $isOtherMonth = $way === self::ENVELOPES && $filled !== $status['month'];
        $passed = $isOtherMonth ? [] : array_filter(array_map(fn (ToolInput $item) => $item->optionalId('category_id'), $items));
        $label = $way === self::ENVELOPES ? 'in_envelope' : 'month_limit';
        $back = match ($way) {
            self::LIMITS => array_map(fn (array $one): array => ['category' => $one['budget']['category'], 'amount' => $one['amount']], array_filter($status['budgets'], fn (array $one) => $one['budget']['category'] !== null)),
            self::ENVELOPES => $api->get('envelopes', ['month' => $status['month']])['data']['envelopes'],
            default => [],
        };
        if ($isOtherMonth && $back !== []) {
            $card->row('month', $status['month'], 'month');
        }
        foreach ($back as $one) {
            if (! in_array($one['category']['id'], $passed, true)) {
                $card->row('comes_back', $one['category']['name'])->row($label, $one['amount'], 'money');
            }
        }
    }
}
