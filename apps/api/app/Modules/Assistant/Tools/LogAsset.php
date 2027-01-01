<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Assets;
use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class LogAsset extends WriteTool
{
    public function name(): string
    {
        return 'log_asset';
    }

    public function description(): string
    {
        return 'Prepares writing down fuel, or what the odometer said, such as "filled up 40 litres for 600 at 52300 km" or "serviced at 60000 km for 1200". With `amount` and `account_id` it records the expense too, so do not call `record_transaction` for it. It needs litres or the odometer: a cost without either is `record_transaction` with `cost_center_id`. Corrects an entry when `log_id` is passed.';
    }

    protected function module(): string
    {
        return 'cost_centers';
    }

    protected function permissions(): array
    {
        return ['cost_centers.create', 'cost_centers.update'];
    }

    protected function fields(): array
    {
        return [
            'cost_center_id' => self::text('Which car or thing.'),
            'log_id' => self::text('The entry to correct, from `logs` of `list_assets`. What it cost is corrected with `change_transaction`.'),
            'litres' => self::text('How much fuel, a plain number such as "41.5".'),
            'is_full_tank' => self::flag('True when the user says that the tank was filled.'),
            'odometer' => ['type' => 'integer', 'description' => 'What it showed, in km. When the user only says how far they drove, ask what it shows.'],
            'amount' => self::amount('What was paid, in the currency of the account.'),
            'account_id' => self::text('The account it was paid from, with `amount`. When the user does not say, take the one they usually use, and say so in `say`.'),
            'category_id' => self::text('The category of the expense. Leave it out for fuel: the app has one.'),
            'transaction_id' => self::text('The expense when it is recorded already, instead of `amount` and `account_id`.'),
            'date' => self::day('The day it happened. Today when left out.'),
            'note' => self::text('Only what the user wants noted, such as what was repaired. Everybody in the workspace reads it.'),
            'attach_photo' => ReceiptPhoto::field(),
        ];
    }

    protected function required(): array
    {
        return ['cost_center_id'];
    }

    public function settle(array $input, string $today): array
    {
        $given = array_filter($input, fn (mixed $value) => $value !== null);

        // An entry that is corrected keeps its day, and one of an expense takes that of the expense.
        return array_filter([$given['log_id'] ?? '', $given['transaction_id'] ?? ''], fn (mixed $id) => $id !== '') === [] ? ['date' => $today, ...array_filter($given, fn (mixed $value) => $value !== '')] : $given;
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $asset = $api->get('cost-centers/'.$input->id('cost_center_id'))['data'];
        $fields = [
            ...$input->only('odometer', 'is_full_tank', 'note'),
            ...($input->has('date') ? ['logged_on' => $input->text('date')] : []),
            ...(array_key_exists('litres', $input->values) && $input->values['litres'] !== null ? ['fuel_liters' => $input->text('litres')] : []),
        ];
        $reminders = Assets::reminders($asset['id'], $api);

        return $input->has('log_id') ? self::correct($asset, $fields, $reminders, $input, $api) : self::add($asset, $fields, $reminders, $input, $api);
    }

    /**
     * @param  array<string, mixed>  $asset
     * @param  array<string, mixed>  $fields
     * @param  array<string, array<string, mixed>>  $reminders
     */
    private static function add(array $asset, array $fields, array $reminders, ToolInput $input, InnerApi $api): Card
    {
        $isRecorded = $input->has('transaction_id');
        if ($input->has('amount') !== $input->has('account_id') || ($isRecorded && ($input->has('amount') || $input->has('category_id')))) {
            throw Refusal::input('An expense takes both `amount` and `account_id`, or only `transaction_id` when it is recorded already.');
        }
        if ($input->has('amount')) {
            $account = $api->get('accounts/'.$input->id('account_id'))['data'];
            $fields += ['account_id' => $account['id'], 'amount' => $input->money('amount', $account['currency']), ...$input->only('category_id')];
        } elseif ($isRecorded) {
            $fields['transaction_id'] = $input->id('transaction_id');
        } elseif ($input->has(ReceiptPhoto::MESSAGE)) {
            throw Refusal::input('A photo is attached to the expense, and there is none here. Name the `amount` and the `account_id`, or leave `attach_photo` out.');
        }
        $log = $api->ask('POST', "cost-centers/{$asset['id']}/logs", $fields)['data'];
        // Not in the answer for who may record an expense and not see it. They would approve what is not on the card.
        $made = $log['expense'] === null ? null : $api->get('transactions/'.$log['expense']['transaction_id'])['data'];
        if ($made === null && isset($fields['amount'])) {
            throw Refusal::input('The user may not see transactions here, so the expense cannot be shown to them. They can write it down on the page of the car.');
        }

        $card = Card::of(match (true) {
            $log['fuel_liters'] !== null => 'fuel_log',
            $made !== null => 'asset_cost',
            default => 'odometer_log',
        }, $log['fuel_liters'] !== null ? 'fuel' : ($made !== null ? 'wrench' : AssetCards::icon($asset)))->for($asset['name'])->amount($log['expense']['amount'] ?? null)->links('cost_center', $asset['id'])
            ->note($made === null ? 'no_money' : ($isRecorded ? 'log_of_recorded' : 'log_recorded'))
            ->row('asset', $asset['name']);
        if ($made !== null) {
            $card->row('from', $made['account']['name'])->row('for', $isRecorded ? $made['description'] : null)->row('category', TransactionCards::categories($made))
                ->row('total', $log['expense']['total'] === $log['expense']['amount'] ? null : $log['expense']['total'], 'money');
        }
        $card->row('litres', $log['fuel_liters'])->row('full_tank', $log['is_full_tank'] ? 'yes' : null, 'choice')->row('odometer', AssetCards::km($log['odometer']))
            ->row('date', $log['logged_on'], 'date')->row('note', $log['note'])
            // The money is hidden with its account, the entry is not.
            ->row('visibility', ($made['visibility'] ?? null) === 'private' ? 'log_only' : 'everyone', 'choice')
            ->row('status', ($made['status'] ?? 'posted') === 'posted' ? null : $made['status'], 'choice');

        return ReceiptPhoto::attach(AssetCards::changed($card, $asset['id'], $reminders, $api), $input, $api, $made['id'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $asset
     * @param  array<string, mixed>  $fields
     * @param  array<string, array<string, mixed>>  $reminders
     */
    private static function correct(array $asset, array $fields, array $reminders, ToolInput $input, InnerApi $api): Card
    {
        if (array_filter(['amount', 'account_id', 'category_id', 'transaction_id', ReceiptPhoto::MESSAGE], $input->has(...)) !== []) {
            throw Refusal::input('Here only the day, the litres, the odometer and the note are corrected. The expense is a transaction: use `change_transaction` with the `transaction_id` in `logs` of `list_assets`.');
        }
        $before = Assets::log($asset['id'], $input->id('log_id'), $api);
        $after = $api->ask('PATCH', "cost-centers/{$asset['id']}/logs/{$before['id']}", $fields)['data'];
        $word = fn (bool $is): string => $is ? 'yes' : 'no';

        $card = Card::of('change_log', 'pencil')->for($asset['name'])->links('cost_center', $asset['id'])
            ->change('litres', $before['fuel_liters'], $after['fuel_liters'])
            ->change('full_tank', $word($before['is_full_tank']), $word($after['is_full_tank']), 'choice')
            ->change('odometer', AssetCards::km($before['odometer']), AssetCards::km($after['odometer']))
            ->change('date', $before['logged_on'], $after['logged_on'], 'date')
            ->change('note', $before['note'], $after['note']);
        if (! $card->hasRows()) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }
        if ($after['expense'] !== null) {
            $card->note('log_expense_stays');
        }

        return AssetCards::changed($card, $asset['id'], $reminders, $api);
    }
}
