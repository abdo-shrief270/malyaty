<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Kernel\Money\Money;

final class ListSharedExpenses extends ReadTool
{
    /** So many that what belongs together, such as a trip, is nearly always on one page and has its totals. */
    private const int LIMIT = 50;

    public function name(): string
    {
        return 'list_shared_expenses';
    }

    public function description(): string
    {
        return 'Expenses the user paid for others too, the last day first: what was paid, the user\'s own part, and the part of each person with what is still owed. A share without a contact is the user\'s. When all that fit are in one answer, `totals` has the sums of them for each currency, over all and for each person. To note that somebody paid their part, use `settle_due` with the id of the `due` of their share.';
    }

    protected function module(): string
    {
        return 'shared_expenses';
    }

    protected function permissions(): array
    {
        return ['shared_expenses.view'];
    }

    protected function fields(): array
    {
        return [
            'contact_id' => self::text('Only those shared with this contact.'),
            'group_label' => self::text('Only with this label, written exactly as it is, such as that of a trip.'),
            'transaction_id' => self::text('Only the split of this expense.'),
            'status' => self::choice(['open', 'settled'], '`open` while somebody owes a part.'),
            'from' => self::day('The first day.'),
            'to' => self::day('The last day.'),
            'cursor' => self::text('`next_cursor` of the answer before, for more of the same.'),
        ];
    }

    public function read(ToolInput $input, InnerApi $api): array
    {
        $answer = $api->get('shared-expenses', ['limit' => self::LIMIT, ...$input->only('cursor'), 'filter' => [
            ...$input->only('contact_id', 'group_label', 'transaction_id', 'status'),
            'occurred_on' => $input->only('from', 'to'),
        ]]);
        if (count($answer['data']) > 1 && ! $input->has('cursor') && $answer['meta']['next_cursor'] === null) {
            $answer['totals'] = self::totals($answer['data']);
        }

        return $answer;
    }

    /**
     * Claude may not add up, and "what did the trip cost me" is what people ask.
     *
     * @param  array<array<string, mixed>>  $splits
     * @return list<array<string, mixed>> one for each currency
     */
    private static function totals(array $splits): array
    {
        $totals = $people = [];
        foreach ($splits as $split) {
            $currency = $split['total']['currency'];
            foreach (['total', 'own_part', 'others_part', 'still_owed'] as $field) {
                $totals[$currency][$field] = self::sum($totals[$currency][$field] ?? null, $split[$field]);
            }
            foreach (SplitExpense::others($split) as $id => $share) {
                $person = $people[$currency][$id] ?? null;
                $people[$currency][$id] = [
                    'contact' => $share['contact'],
                    'part' => self::sum($person['part'] ?? null, $share['amount']),
                    'still_owed' => self::sum($person['still_owed'] ?? null, $share['due']['remaining']),
                ];
            }
        }

        return array_map(fn (string $currency): array => [...$totals[$currency], 'by_person' => array_values($people[$currency] ?? [])], array_keys($totals));
    }

    /**
     * @param  array{amount: int, currency: string}|null  $sum
     * @param  array{amount: int, currency: string}  $amount
     * @return array{amount: int, currency: string}
     */
    private static function sum(?array $sum, array $amount): array
    {
        return $sum === null ? $amount : Money::fromArray($sum)->plus(Money::fromArray($amount))->toArray();
    }
}
