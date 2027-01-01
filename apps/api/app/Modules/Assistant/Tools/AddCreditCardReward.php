<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class AddCreditCardReward extends WriteTool
{
    public function name(): string
    {
        return 'add_credit_card_reward';
    }

    public function description(): string
    {
        return 'Prepares a note of cashback or points a credit card gave. It moves no money: cashback that reached an account is an income of its own.';
    }

    protected function module(): string
    {
        return 'credit_cards';
    }

    protected function permissions(): array
    {
        return ['credit_cards.manage', 'accounts.update'];
    }

    protected function fields(): array
    {
        return [
            'account_id' => self::text('The account of the card.'),
            'kind' => self::choice(['cashback', 'points']),
            'value' => self::amount('How much money, or how many points.'),
            'date' => self::day('Today when left out.'),
            'note' => self::text('Only what the user wants noted.'),
        ];
    }

    protected function required(): array
    {
        return ['account_id', 'kind', 'value'];
    }

    public function settle(array $input, string $today): array
    {
        return ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->id('account_id');
        $account = $api->get("accounts/{$id}/card")['data']['account'];
        $points = $input->text('kind') === 'points' ? filter_var($input->text('value'), FILTER_VALIDATE_INT) : null;
        if ($points === false) {
            throw Refusal::input('`value` must be a whole number of points.');
        }
        $reward = $api->ask('POST', "accounts/{$id}/rewards", [
            'kind' => $input->text('kind'), 'earned_on' => $input->text('date'), ...$input->only('note'),
            'value' => $points ?? $input->money('value', $account['currency'])->amount,
        ])['data'];

        return self::shown(Card::of($reward['kind'], 'coins'), $reward, $account)->note('reward_only')->row('visibility', $account['visibility'], 'choice')->links('card', $id);
    }

    /** For DeleteRecord. There is no route for one reward, and what is taken back is among the newest. */
    public static function delete(ToolInput $input, InnerApi $api): Card
    {
        $path = "accounts/{$input->id('account_id')}";
        $id = $input->id('id');
        $account = $api->get("{$path}/card")['data']['account'];
        $reward = array_find($api->get("{$path}/rewards", ['limit' => 100])['data'], fn (array $one): bool => $one['id'] === $id) ?? throw Refusal::input('There is no such note on this card. Look in `list_credit_cards` with `account_id`.');
        $api->ask('DELETE', "{$path}/rewards/{$id}");

        return self::shown(Card::of('delete_reward', 'trash-2')->danger('reward_gone'), $reward, $account);
    }

    /**
     * @param  array<string, mixed>  $reward
     * @param  array<string, mixed>  $account
     */
    public static function shown(Card $card, array $reward, array $account): Card
    {
        $isMoney = $reward['kind'] === 'cashback';

        return $card->for($account['name'])->amount($isMoney ? ['amount' => $reward['value'], 'currency' => $account['currency']] : null)
            ->row('credit_card', $account['name'])
            ->row('points', $isMoney ? null : (string) $reward['value'])
            ->row('date', $reward['earned_on'], 'date')
            ->row('note', $reward['note']);
    }
}
