<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;

/** What the tools about transactions say on their cards, from `Transaction` of the API. */
final class TransactionCards
{
    /** @param  array<string, mixed>  $transaction */
    public static function new(array $transaction): Card
    {
        $card = Card::of($transaction['type'], self::icon($transaction))->for(self::summary($transaction))
            ->amount($transaction['amount'], $transaction['type'] === 'income' ? 1 : 0);
        if ($transaction['type'] === 'transfer') {
            [$from, $to] = self::ends($transaction);
            $card->row('from', $from)->row('into', $to);
            $other = $transaction['counterpart']['amount'] ?? null;
            if ($other !== null && $other['currency'] !== $transaction['amount']['currency']) {
                $card->row('received', $other, 'money');
            }
        } else {
            $card->row($transaction['type'] === 'income' ? 'into' : 'from', $transaction['account']['name'])
                ->row('category', self::categories($transaction));
        }

        return $card->row('contact', $transaction['contact']['name'] ?? null)
            ->row('for', $transaction['description'])
            ->row('date', $transaction['occurred_on'], 'date')
            ->row('visibility', $transaction['visibility'] === 'private' ? 'private' : null, 'choice')
            ->row('status', $transaction['status'] === 'posted' ? null : $transaction['status'], 'choice')
            ->links('transaction', $transaction['id']);
    }

    /** @param  array<string, mixed>  $transaction */
    public static function icon(array $transaction): string
    {
        return ['income' => 'arrow-down-left', 'expense' => 'arrow-up-right'][$transaction['type']] ?? 'arrow-left-right';
    }

    /** @param  array<string, mixed>  $transaction */
    public static function summary(array $transaction): ?string
    {
        return $transaction['description'] ?? self::categories($transaction) ?? $transaction['contact']['name'] ?? $transaction['account']['name'];
    }

    /** @param  array<string, mixed>  $transaction */
    public static function categories(array $transaction): ?string
    {
        $names = array_unique(array_filter(array_map(fn (array $line) => $line['category']['name'] ?? null, $transaction['lines'])));

        return $names === [] ? null : implode(' + ', $names);
    }

    /** @param  array<string, mixed>  $transaction  which has only the ids of its projects */
    public static function project(array $transaction, InnerApi $api): ?string
    {
        $ids = array_unique(array_filter(array_column($transaction['lines'], 'project_id')));

        return $ids === [] ? null : implode(' + ', array_map(fn (string $id): string => $api->get("projects/{$id}")['data']['name'], $ids));
    }

    /**
     * @param  array<string, mixed>  $transfer
     * @return array{string|null, string|null} from and to
     */
    public static function ends(array $transfer): array
    {
        $ends = [$transfer['account']['name'], $transfer['counterpart']['account']['name'] ?? null];

        return $transfer['direction'] === 'in' ? array_reverse($ends) : $ends;
    }
}
