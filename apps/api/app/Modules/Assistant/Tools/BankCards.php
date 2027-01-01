<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;

/** What the cards of the chat say about a credit card, from `Card` of the API. */
final class BankCards
{
    /** @return array<string, mixed>|null null when it is no credit card, for who may not see it, and while the feature is off */
    public static function one(InnerApi $api, string $accountId): ?array
    {
        try {
            return $api->get("accounts/{$accountId}/card")['data'];
        } catch (Refusal $e) {
            return $e->isOutOfReach() || $e->status === 404 ? null : throw $e;
        }
    }

    /**
     * What is to pay and what can still be used, where that is something else now.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function changed(Card $card, ?array $before, ?array $after): Card
    {
        if (($after['settings'] ?? null) === null) {
            return $card;
        }
        $toPay = fn (?array $one): ?array => $one['to_pay']['amount'] ?? null;
        $nothing = ['amount' => 0, 'currency' => $after['account']['currency']];

        return $card->change('to_pay', $toPay($before), $toPay($after) ?? ($toPay($before) === null ? null : $nothing), 'money')
            ->change('pay_by', $before['to_pay']['due_on'] ?? null, $after['to_pay']['due_on'] ?? $before['to_pay']['due_on'] ?? null, 'date')
            ->change('limit_left', $before['available'] ?? null, $after['available'], 'money');
    }
}
