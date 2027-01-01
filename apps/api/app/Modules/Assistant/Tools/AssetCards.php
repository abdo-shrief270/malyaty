<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Assets;
use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;

/** What the cards say about cars, homes and other things with running costs, from CostCenters of the API. */
final class AssetCards
{
    /** @param  array<string, mixed>  $asset */
    public static function icon(array $asset): string
    {
        return ['vehicle' => 'car', 'property' => 'house'][$asset['type']] ?? 'wrench';
    }

    public static function km(?int $km): ?string
    {
        return $km === null ? null : number_format($km);
    }

    /**
     * Which of them a transaction is for. Null too for who may not see them, or while they are off.
     *
     * @param  array<string, mixed>  $transaction  which has only their ids
     */
    public static function of(array $transaction, InnerApi $api): ?string
    {
        $ids = array_unique(array_filter(array_column($transaction['lines'], 'cost_center_id')));
        try {
            return $ids === [] ? null : implode(' + ', array_map(fn (string $id): string => $api->get("cost-centers/{$id}")['data']['name'], $ids));
        } catch (Refusal $e) {
            return $e->isOutOfReach() ? null : throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function state(Card $card, array $before, array $after): Card
    {
        return $card->change('reminder_state', $before['state'], $after['state'], 'choice');
    }

    /**
     * The reminders that an odometer makes due, or not due any more.
     *
     * @param  array<string, array<string, mixed>>  $before  from Assets::reminders()
     */
    public static function changed(Card $card, string $assetId, array $before, InnerApi $api): Card
    {
        foreach ($before === [] ? [] : Assets::reminders($assetId, $api) as $id => $reminder) {
            if (isset($before[$id]) && $before[$id]['state'] !== $reminder['state']) {
                self::state($card->row('reminder', $reminder['title']), $before[$id], $reminder);
            }
        }

        return $card;
    }

    /** Deletes an entry of fuel or odometer, with its expense when that is asked for. */
    public static function deleteLog(string $assetId, string $id, bool $withExpense, InnerApi $api): Card
    {
        $asset = $api->get("cost-centers/{$assetId}")['data'];
        $log = Assets::log($assetId, $id, $api);
        $withExpense = $withExpense && $log['expense'] !== null;
        $made = $log['expense'] === null ? null : $api->get('transactions/'.$log['expense']['transaction_id'])['data'];
        $goals = $withExpense ? GoalCards::all($api) : [];
        $reminders = Assets::reminders($assetId, $api);
        $api->ask('DELETE', "cost-centers/{$assetId}/logs/{$id}".($withExpense ? '?cancel_transaction=true' : ''));

        $card = Card::of('delete_asset_log', 'trash-2')->for($asset['name'])
            // All of the expense is cancelled, also what was for something else.
            ->amount($withExpense ? $log['expense']['total'] : null)
            ->danger($withExpense ? 'log_gone_cancelled' : ($log['expense'] === null ? 'gone' : 'log_gone'))
            ->row('asset', $asset['name'])->row('from', $withExpense ? $made['account']['name'] : null)->row('for', $withExpense ? $made['description'] : null)
            ->row('litres', $log['fuel_liters'])->row('odometer', self::km($log['odometer']))->row('date', $log['logged_on'], 'date')->row('note', $log['note']);

        return GoalCards::changed(self::changed($card, $assetId, $reminders, $api), $goals, $api);
    }

    public static function deleteReminder(string $assetId, string $id, InnerApi $api): Card
    {
        $reminder = Assets::reminders($assetId, $api)[$id] ?? throw Refusal::input('There is no such reminder for this one. `list_assets` with `cost_center_id` has them.');
        $api->ask('DELETE', "cost-centers/{$assetId}/reminders/{$id}");

        return Card::of('delete_asset_reminder', 'trash-2')->for($reminder['title'])->danger('gone')
            ->row('what', $reminder['title'])->row('asset', $reminder['cost_center']['name'])
            ->row('remind_on', $reminder['due_on'], 'date')->row('remind_at_km', self::km($reminder['due_odometer']));
    }
}
