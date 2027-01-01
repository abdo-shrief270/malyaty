<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Currency\Support\ExchangeRates;

/** What the cards about things that are owned say, from `Holding` of the API, and of what a certificate has planned in `scheduled`. */
final class HoldingCards
{
    private const array ICONS = ['gold' => 'gem', 'certificate' => 'landmark', 'deposit' => 'landmark', 'vehicle' => 'car', 'property' => 'house', 'equipment' => 'wrench'];

    /** @param  array<string, mixed>  $holding */
    public static function icon(array $holding): string
    {
        return self::ICONS[$holding['type']] ?? 'package';
    }

    /** @param  array<string, mixed>  $holding */
    public static function isSavings(array $holding): bool
    {
        return in_array($holding['type'], ['certificate', 'deposit'], true);
    }

    /**
     * Whether its payouts are planned, also while `scheduled` is off.
     *
     * @param  array<string, mixed>  $holding
     */
    public static function isPlanned(array $holding): bool
    {
        return isset($holding['payout']['scheduled_item_id']);
    }

    /** The name of the certificate or deposit whose payouts these are, when there is one that the member may see. */
    public static function paying(string $itemId, InnerApi $api): ?string
    {
        try {
            foreach (['certificate', 'deposit'] as $type) {
                foreach ($api->get('holdings', ['filter' => ['type' => $type]])['data'] as $holding) {
                    if (($holding['payout']['scheduled_item_id'] ?? null) === $itemId) {
                        return $holding['name'];
                    }
                }
            }
        } catch (Refusal $e) {
            return $e->isOutOfReach() ? null : throw $e;
        }

        return null;
    }

    /**
     * The plan of its payouts, when there is one that the member may see.
     *
     * @param  array<string, mixed>  $holding
     * @return array{item: array<string, mixed>, waiting: array<string, string>}|null with the days that wait to be confirmed by now
     */
    public static function plan(array $holding, InnerApi $api): ?array
    {
        $id = $holding['payout']['scheduled_item_id'] ?? null;
        if ($id === null) {
            return null;
        }
        try {
            $item = $api->get("scheduled-items/{$id}")['data'];
            $days = $api->get('scheduled-occurrences', ['limit' => 100, 'filter' => ['scheduled_item_id' => $id, 'status' => 'open', 'due_on' => ['to' => app(ExchangeRates::class)->today()]]])['data'];
        } catch (Refusal $e) {
            // Not theirs to see, or `scheduled` is off: the holding says all there is.
            return $e->isOutOfReach() ? null : throw $e;
        }

        return ['item' => $item, 'waiting' => array_column($days, 'due_on', 'id')];
    }

    /**
     * What becomes of the plan with a change: what is another in it, unless the same stands on the card for the holding already, and the
     * days that are cancelled. Somebody may have changed the plan on its own.
     *
     * @param  array{array<string, mixed>, array{item: array<string, mixed>, waiting: array<string, string>}|null}  $before  the holding and its plan
     * @param  array{array<string, mixed>, array{item: array<string, mixed>, waiting: array<string, string>}|null}  $after
     */
    public static function changedPlan(Card $card, array $before, array $after): Card
    {
        [[$holding, $plan], [$newHolding, $newPlan]] = [$before, $after];
        if ($plan === null && $newPlan !== null) {
            $card->row('category', $newPlan['item']['category']['name'] ?? null);
        }
        if ($plan !== null && $newPlan !== null) {
            $said = self::planned($holding, $newHolding);
            foreach (self::ofPlan($plan['item'], $newPlan['item']) as $label => [$type, $was, $is]) {
                if ([$was, $is] !== $said[$label]) {
                    $card->change($label, $was, $is, $type);
                }
            }
        }
        foreach (array_diff_key($plan['waiting'] ?? [], $newPlan['waiting'] ?? []) as $day) {
            $card->row('not_waiting', $day, 'date');
        }

        return $card;
    }

    /**
     * @param  array<string, mixed>  $was
     * @param  array<string, mixed>  $is
     * @return array<string, array{string, mixed, mixed}>
     */
    private static function ofPlan(array $was, array $is): array
    {
        $rhythm = fn (array $item): array => [$item['schedule']['frequency'], $item['schedule']['interval']];

        return [
            'planned_title' => ['text', $was['title'], $is['title']],
            'planned_amount' => ['money', $was['amount'], $is['amount']],
            'planned_into' => ['text', $was['account']['name'], $is['account']['name']],
            'often' => ['rhythm', $rhythm($was), $rhythm($is)],
            'planned_first' => ['date', $was['schedule']['starts_on'], $is['schedule']['starts_on']],
            'planned_last' => ['date', $was['schedule']['last_on'], $is['schedule']['last_on']],
        ];
    }

    /**
     * The same of the holding, as its own lines say it.
     *
     * @param  array<string, mixed>  $was
     * @param  array<string, mixed>  $is
     * @return array<string, array{mixed, mixed}>
     */
    private static function planned(array $was, array $is): array
    {
        $rhythm = fn (array $holding): array => [$holding['payout']['frequency'] ?? null, 1];

        return [
            'planned_title' => [$was['name'], $is['name']],
            'planned_amount' => [$was['payout']['amount'] ?? null, $is['payout']['amount'] ?? null],
            'planned_into' => [$was['payout']['account']['name'] ?? null, $is['payout']['account']['name'] ?? null],
            'often' => [$rhythm($was), $rhythm($is)],
            'planned_first' => [$was['payout']['next_on'] ?? null, $is['payout']['next_on'] ?? null],
            'planned_last' => [$was['matures_on'], $is['matures_on']],
        ];
    }
}
