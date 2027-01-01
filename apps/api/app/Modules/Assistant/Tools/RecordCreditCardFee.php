<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class RecordCreditCardFee extends WriteTool
{
    public function name(): string
    {
        return 'record_credit_card_fee';
    }

    public function description(): string
    {
        return 'Prepares recording one of the `suggestions` of `list_credit_cards`, when the user says that the bank took it or wants it recorded. Any other fee is `record_transaction` on the card.';
    }

    protected function module(): string
    {
        return 'credit_cards';
    }

    protected function permissions(): array
    {
        return ['transactions.create'];
    }

    protected function fields(): array
    {
        return [
            'account_id' => self::text('The account of the card.'),
            'kind' => self::choice(['late_fee', 'interest', 'annual_fee']),
            'amount' => self::amount('What the bank really took, when the user says it.'),
            'date' => self::day('The day it was taken. Today when left out.'),
        ];
    }

    protected function required(): array
    {
        return ['account_id', 'kind'];
    }

    public function settle(array $input, string $today): array
    {
        return ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = "accounts/{$input->id('account_id')}/card/suggestions";
        $found = array_find($api->get($path)['data'], fn (array $one): bool => $one['kind'] === $input->text('kind'))
            ?? throw Refusal::input('This is not suggested: it is recorded already, or the settings of the card do not say it. What the bank took all the same is `record_transaction` on the card.');
        $made = $api->ask('POST', $path, [
            'kind' => $found['kind'], 'statement_id' => $found['statement_id'], 'occurred_on' => $input->text('date'),
            ...($input->has('amount') ? ['amount' => $input->money('amount', $found['amount']['currency'])] : []),
        ])['data'];
        $card = TransactionCards::new($api->get("transactions/{$made['transaction_id']}")['data']);

        return $input->has('amount') ? $card : $card->note('fee_worked_out');
    }
}
