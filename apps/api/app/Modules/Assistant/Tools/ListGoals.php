<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

final class ListGoals extends ReadTool
{
    public function name(): string
    {
        return 'list_goals';
    }

    public function description(): string
    {
        return 'What the user saves for, with the target, what is saved, what is missing and, for one with a day, `suggested_monthly`: what to put aside each month to get there. `needed_each_month` is that for all of them. With `goal_id`, one goal with its `contributions`, which is what was put in and when.';
    }

    protected function module(): string
    {
        return 'goals';
    }

    protected function permissions(): array
    {
        return ['goals.view'];
    }

    protected function fields(): array
    {
        return [
            'goal_id' => self::text('Only this one, with what was put in.'),
            'include_archived' => self::flag('Also those that are put away.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $id = $input->optionalId('goal_id');
        if ($id !== null) {
            $put = $api->get("goals/{$id}/contributions", ['limit' => 30, ...$input->only('cursor')]);

            return ['goal' => $api->get("goals/{$id}")['data'], 'meta' => $put['meta'],
                'contributions' => array_map(fn (array $one): array => [...$one, 'by' => $one['created_by']['name'] ?? null], $put['data'])];
        }

        $answer = $api->get('goals', ['limit' => 40, 'filter' => $input->flag('include_archived') === true ? [] : ['status' => 'active,reached'], ...$input->only('cursor')]);
        // Only over all of them it is worth something.
        if (($answer['meta']['next_cursor'] ?? null) === null && ! $input->has('cursor')) {
            $answer['needed_each_month'] = self::eachMonth($answer['data']);
        }

        return $answer;
    }

    /**
     * @param  list<array<string, mixed>>  $goals
     * @return list<array{amount: int, currency: string}> one for each currency
     */
    private static function eachMonth(array $goals): array
    {
        $sums = [];
        foreach ($goals as $goal) {
            if ($goal['status'] === 'active' && $goal['suggested_monthly'] !== null) {
                $amount = Money::fromArray($goal['suggested_monthly']);
                $sums[$amount->currency] = ($sums[$amount->currency] ?? Money::zero($amount->currency))->plus($amount);
            }
        }

        return array_values(array_map(fn (Money $sum): array => $sum->toArray(), $sums));
    }
}
