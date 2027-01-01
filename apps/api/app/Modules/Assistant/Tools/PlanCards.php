<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Kernel\Money\Money;

/** What the cards say about what is paid in parts, from `ScheduledItem` of the API: a loan from a bank, instalments and a gam'eya. */
final class PlanCards
{
    public const array KINDS = ['loan', 'installment', 'card_installment', 'gameya'];

    /** What is paid on top of what was borrowed or bought. In the others it is for the same thing. */
    private const array ON_TOP = ['loan' => 'of_it_interest', 'card_installment' => 'of_it_fee'];

    /**
     * What was recorded for it: what of it counts as spending or income, how far the plan is now, and what others see.
     *
     * @param  array<string, mixed>  $item  as it is now
     * @param  array<string, mixed>  $transaction
     * @param  array{amount: int, currency: string}|null  $principal  what of the money comes off what is owed
     * @param  array<string, mixed>|null  $before  the item, when it is worth saying how far it was
     */
    public static function recorded(Card $card, array $item, array $transaction, ?array $principal, ?array $before = null): Card
    {
        $card->row('visibility', match (true) {
            $transaction['visibility'] !== 'private' => $item['visibility'] === 'private' ? 'workspace' : null,
            default => $item['visibility'] === 'private' ? 'private' : 'paid_hidden',
        }, 'choice');
        if ($item['plan'] === null) {
            return $card;
        }

        $isIn = $transaction['type'] === 'income';
        $onTop = $principal === null || ! isset(self::ON_TOP[$item['kind']]) ? null : Money::fromArray($transaction['amount'])->minus(Money::fromArray($principal));
        if ($onTop?->isPositive() === true) {
            $card->row('off_the_debt', $principal['amount'] === 0 ? null : $principal, 'money')->row(self::ON_TOP[$item['kind']], $onTop->toArray(), 'money');
        }

        return self::progress($card->row('category', TransactionCards::categories($transaction)), $before, $item)->note(match ($item['kind']) {
            'loan' => $onTop?->isPositive() === true ? ($isIn ? 'only_interest_is_income' : 'only_interest_is_spending') : ($isIn ? 'paid_back_to_me' : 'paid_back_by_me'),
            'gameya' => $isIn ? 'gameya_turn' : 'gameya_paid',
            default => 'counts_as_spending',
        });
    }

    /**
     * How many payments are made and what is left.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    public static function progress(Card $card, ?array $before, array $after): Card
    {
        $made = fn (?array $item): ?string => $item === null ? null : "{$item['plan']['paid']} / {$item['plan']['count']}";

        return $card->change('payments_made', $made($before), $made($after))
            ->change($after['kind'] === 'gameya' ? 'still_to_put_in' : 'still_owed', $before['plan']['left'] ?? null, $after['plan']['left'], 'money');
    }

    /**
     * What goes with one that is deleted.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $bankCard  the one it is on, as it was before
     */
    public static function deleted(Card $card, array $item, InnerApi $api, ?array $bankCard): Card
    {
        $card->danger(['gameya' => 'recorded_stays', 'card_installment' => 'card_plan_gone'][$item['kind']] ?? 'plan_gone')->for($item['title'])->row('for', $item['title']);
        self::progress($card, null, $item);

        return $bankCard === null ? $card : BankCards::changed($card, $bankCard, BankCards::one($api, $item['account']['id']));
    }
}
