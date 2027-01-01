<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SaveCreditCard extends WriteTool
{
    /** Which row each has, and how it is shown. A `number` is one of a day or a month, a `rate` is percent or points. */
    private const array ROWS = [
        'limit' => ['limit', 'money'], 'statement_day' => ['statement_day', 'number'], 'due_day' => ['due_day', 'number'], 'min_payment_percent' => ['least_to_pay', 'percent'],
        'monthly_interest_rate' => ['monthly_interest', 'percent'], 'late_fee' => ['late_fee', 'money'], 'annual_fee' => ['yearly_fee', 'money'], 'annual_fee_month' => ['yearly_fee_month', 'choice'],
        'cash_advance_fee_percent' => ['cash_fee', 'percent'], 'reward_type' => ['gives_back', 'choice'], 'reward_rate' => ['gives_back_rate', 'rate'],
    ];

    public function name(): string
    {
        return 'save_credit_card';
    }

    public function description(): string
    {
        return 'Prepares what the bank agreed on for a credit card: its limit, its days and what it takes and gives. The account has to be there. The first time it needs the limit and both days; after that pass only what changes.';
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
        $day = fn (string $description): array => ['type' => 'integer', 'description' => $description];

        return [
            'account_id' => self::text('The account of the card.'),
            'limit' => self::amount('The credit limit.'),
            'statement_day' => $day('On which day of the month the statement comes.'),
            'due_day' => $day('The last day of the month to pay it.'),
            'min_payment_percent' => self::text('The least to pay of a statement, in percent. "5" when left out.'),
            'monthly_interest_rate' => self::text('Interest of a month on what is not paid in time, in percent.'),
            'late_fee' => self::amount('What the bank takes for paying late.'),
            'annual_fee' => self::amount('The yearly fee.'),
            'annual_fee_month' => $day('In which month it is taken, 1 to 12.'),
            'cash_advance_fee_percent' => self::text('What the bank takes for cash, in percent.'),
            'reward_type' => self::choice(['none', 'cashback', 'points']),
            'reward_rate' => self::text('Percent that comes back, or points for each 100.'),
        ];
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->id('account_id');
        // The API takes all settings at once, so nobody may change one between reading and writing them.
        self::holdAccount($id);
        $before = $api->get("accounts/{$id}/card")['data'];
        $settings = array_filter($before['settings'] ?? [], fn (mixed $value): bool => $value !== null);
        foreach (self::ROWS as $field => [, $type]) {
            if ($input->has($field)) {
                $settings[$field] = match (true) {
                    $type === 'money' => $input->money($field, $before['account']['currency']),
                    in_array($type, ['percent', 'rate'], true) => rtrim((string) $input->text($field), ' %'),
                    default => $input->values[$field],
                };
            }
        }
        $after = $api->ask('PUT', "accounts/{$id}/card", $settings)['data'];

        $card = Card::of('credit_card', 'credit-card')->for($after['account']['name'])->links('card', $id)->row('credit_card', $after['account']['name']);
        $unchanged = $card->toArray();
        foreach (self::ROWS as $field => [$label, $type]) {
            $card->change($label, self::shown($before, $field), self::shown($after, $field), in_array($type, ['money', 'choice'], true) ? $type : 'text');
        }
        if ($card->toArray() === $unchanged) {
            throw Refusal::input('Nothing would change: it is like that already.');
        }
        $changesDays = $before['settings'] !== null && array_diff_assoc(self::days($after), self::days($before)) !== [];

        return BankCards::changed($changesDays ? $card->note('card_days') : $card, $before, $after)->row('visibility', $after['account']['visibility'], 'choice');
    }

    /**
     * @param  array<string, mixed>  $card
     * @return mixed null for what the bank does not take or give
     */
    private static function shown(array $card, string $field): mixed
    {
        $type = self::ROWS[$field][1];
        $value = $card['settings'][$field] ?? null;

        return match (true) {
            in_array($value, [null, '0', 'none'], true), $type === 'money' && $value['amount'] === 0 => null,
            $type === 'money' => $value,
            $type === 'percent', $type === 'rate' && $card['settings']['reward_type'] === 'cashback' => $value.'%',
            default => (string) $value,
        };
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed> what a statement goes by
     */
    private static function days(array $card): array
    {
        return array_intersect_key($card['settings'], array_flip(['statement_day', 'due_day', 'min_payment_percent']));
    }
}
