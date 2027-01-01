<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;

/** What the cards say about goals, from `Goal` of the API. */
final class GoalCards
{
    /**
     * How far a goal is now, and was before.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function progress(Card $card, array $before, array $after): Card
    {
        return $card->change('saved', $before['saved'], $after['saved'], 'money')->row('missing', $after['missing']['amount'] === 0 ? null : $after['missing'], 'money')
            ->change('goal_status', $before['status'], $after['status'], 'choice');
    }

    /**
     * The goals that changed with something else, such as a transaction that money was put aside from.
     *
     * @param  array<string, array<string, mixed>>  $before  from all()
     */
    public static function changed(Card $card, array $before, InnerApi $api): Card
    {
        foreach ($before === [] ? [] : self::all($api) as $id => $goal) {
            if (isset($before[$id]) && $before[$id]['saved'] !== $goal['saved']) {
                self::progress($card->row('goal', $goal['name']), $before[$id], $goal);
            }
        }

        return $card;
    }

    /** @return array<string, array<string, mixed>> by id. None for who may not see goals, or while they are off */
    public static function all(InnerApi $api): array
    {
        $goals = [];
        $cursor = null;
        try {
            do {
                $answer = $api->get('goals', ['limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]);
                $goals += array_column($answer['data'], null, 'id');
            } while (($cursor = $answer['meta']['next_cursor'] ?? null) !== null);
        } catch (Refusal $e) {
            return $e->isOutOfReach() ? [] : throw $e;
        }

        return $goals;
    }
}
