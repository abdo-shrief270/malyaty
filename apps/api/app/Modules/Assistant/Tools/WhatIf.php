<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

final class WhatIf extends ReadTool
{
    public function name(): string
    {
        return 'what_if';
    }

    public function description(): string
    {
        return 'What the balance would be if something were different, such as "what if I buy a laptop for 30000 in March". It saves nothing, so answer at once. Each answer has the lowest balance and the end of each month, as it is and with the changes; `difference` is by how much they move, with a minus for less. Only what is planned in the app is counted, not food and the like, unless `with_everyday_spending`. Without `changes`, the scenarios the user kept, or with `scenario_id` one of them.';
    }

    protected function module(): string
    {
        return 'planning';
    }

    protected function permissions(): array
    {
        return ['planning.view'];
    }

    public function isOffered(WorkspaceContext $context, WorkspaceEntitlements $entitlements): bool
    {
        return parent::isOffered($context, $entitlements) && AheadView::mayRead($context);
    }

    protected function fields(): array
    {
        return [
            'changes' => ['type' => 'array', 'maxItems' => 20, 'description' => 'Everything that would be different, together.', 'items' => ['type' => 'object', 'properties' => [
                'type' => self::choice(['purchase', 'monthly', 'change_item', 'leave_out'], 'Buy something once; something new every month; another amount for something that repeats; something that repeats stops now.'),
                'title' => self::text('What it is, in a few words, for the first two.'),
                'amount' => self::amount('Of each time. Not for `leave_out`.'),
                'currency' => self::text('ISO 4217 code, when it is another than usual.'),
                'on' => self::day('The day of a `purchase`, or the first one of a `monthly`. When the user names only a month, its first day, or today in this month.'),
                'direction' => self::choice(['in', 'out'], 'Of a `monthly`.'),
                'scheduled_id' => self::text('From `list_scheduled`, for the last two.'),
                'from_month' => self::text('The first month of the other amount, as YYYY-MM.'),
            ]]],
            'scenario_id' => self::text('One that was kept.'),
            'months' => ['type' => 'integer', 'description' => 'How far to look, 1 to 12. When left out, far enough.'],
            'with_everyday_spending' => self::flag('True to take off what they spend on an average day too.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $everyday = $input->flag('with_everyday_spending') === true;
        if (($input->values['changes'] ?? []) !== []) {
            $changes = ScenarioChanges::read($input, $api);

            return self::outcome($changes, [], $api->ask('POST', 'scenarios/preview', ['adjustments' => $changes, 'months' => self::months($input, $changes), 'variable' => $everyday])['data']);
        }

        $id = $input->optionalId('scenario_id');
        if ($id !== null) {
            $scenario = $api->get("scenarios/{$id}")['data'];
            $query = ['months' => self::months($input, $scenario['adjustments'], isKept: true), 'variable' => (int) $everyday];

            return ['name' => $scenario['name'], ...self::outcome($scenario['adjustments'], $scenario['items'], $api->get("scenarios/{$id}/forecast", $query)['data'])];
        }

        $query = ['months' => self::months($input, []), 'variable' => (int) $everyday];
        $scenarios = $api->get('scenarios', $query)['data'];
        $needed = self::months($input, array_values(array_merge(...array_column($scenarios, 'adjustments'))), isKept: true);
        if ($needed > $query['months']) {
            $scenarios = $api->get('scenarios', [...$query, 'months' => $needed])['data'];
        }

        return ['kept' => count($scenarios), 'months' => $needed, 'scenarios' => array_map(fn (array $one): array => [
            'scenario_id' => $one['id'], 'name' => $one['name'], 'changes' => ScenarioChanges::show($one['adjustments'], $one['items'], $one['outcome']['ignored']),
            'lowest_with_changes' => AheadView::lowest($one['outcome']['lowest']), 'difference' => $one['outcome']['difference'],
        ], $scenarios)];
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @param  bool  $isKept  what is further away than the app can look is then shown without it, and not refused
     */
    private static function months(ToolInput $input, array $changes, bool $isKept = false): int
    {
        $start = ScenarioChanges::lastStart($changes);

        return AheadView::months($input, $start, isStart: $start !== null, orAll: $isKept);
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @param  list<array{id: string, title: string}>  $items
     * @param  array<string, mixed>  $forecast
     * @return array<string, mixed>
     */
    private static function outcome(array $changes, array $items, array $forecast): array
    {
        // The last day of each month stays.
        $months = array_column(array_map(fn (array $day): array => ['month' => substr($day['on'], 0, 7), 'as_it_is' => $day['balance'], 'with_changes' => $day['with_changes']], $forecast['points']), null, 'month');

        return [
            'changes' => ScenarioChanges::show($changes, $items, $forecast['ignored']),
            'looks_until' => $forecast['to'],
            'lowest_as_it_is' => AheadView::lowest($forecast['lowest']),
            'lowest_with_changes' => AheadView::lowest($forecast['lowest_with_changes']),
            'difference' => $forecast['difference'],
            'end_of_each_month' => array_values($months),
            'everyday_spending' => $forecast['everyday'],
            'currencies_left_out' => $forecast['missing_currencies'],
        ];
    }
}
