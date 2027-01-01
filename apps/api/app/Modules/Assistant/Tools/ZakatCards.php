<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;

/** What the cards say about the zakat of the acting member. The API answers nobody's but theirs, so nothing of it can be on a card of somebody else. */
final class ZakatCards
{
    public const string ICON = 'heart-handshake';

    /** @return array<string, array<string, mixed>> what was kept for each year, by id. None for who may not use it, or while it is off */
    public static function years(InnerApi $api): array
    {
        $years = [];
        $cursor = null;
        try {
            do {
                $answer = $api->get('zakat/calculations', ['limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]);
                $years += array_column($answer['data'], null, 'id');
            } while (($cursor = $answer['meta']['next_cursor'] ?? null) !== null);
        } catch (Refusal $e) {
            return $e->isOutOfReach() ? [] : throw $e;
        }

        return $years;
    }

    /**
     * What is left to pay by now, when it changed with a transaction that paid some of it.
     *
     * @param  array<string, array<string, mixed>>  $before  from years()
     */
    public static function changed(Card $card, array $before, InnerApi $api): Card
    {
        foreach ($before === [] ? [] : self::years($api) as $id => $year) {
            if (isset($before[$id])) {
                $card->change('zakat_left', $before[$id]['left'], $year['left'], 'money');
            }
        }

        return $card;
    }
}
