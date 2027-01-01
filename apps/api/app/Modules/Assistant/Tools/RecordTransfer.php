<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class RecordTransfer extends WriteTool
{
    public function name(): string
    {
        return 'record_transfer';
    }

    public function description(): string
    {
        return 'Prepares money moved between two of the user\'s own accounts, such as cash taken from the bank or a credit card paid off: `to_account_id` is the card then, and `list_credit_cards` says what is to pay. It is neither income nor spending.';
    }

    protected function permissions(): array
    {
        return ['transactions.create'];
    }

    protected function fields(): array
    {
        return [
            'from_account_id' => self::text('The account the money left.'),
            'to_account_id' => self::text('The account it arrived in.'),
            'amount' => self::amount('What left, in the currency of the first account.'),
            'received' => self::amount('What arrived, in the currency of the second account. Only when the currencies differ and the user says it: otherwise today\'s rate is used.'),
            'description' => self::text('What it was for, when the user says it.'),
            'date' => self::day('The day it happened. Today when left out.'),
        ];
    }

    protected function required(): array
    {
        return ['from_account_id', 'to_account_id', 'amount'];
    }

    public function settle(array $input, string $today): array
    {
        return ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $from = $api->get('accounts/'.$input->id('from_account_id'))['data'];
        $to = $api->get('accounts/'.$input->id('to_account_id'))['data'];

        $bankCard = $to['type'] === 'credit_card' ? BankCards::one($api, $to['id']) : null;

        $card = TransactionCards::new($api->ask('POST', 'transactions/transfer', [
            'from_account_id' => $from['id'],
            'to_account_id' => $to['id'],
            'amount' => $input->money('amount', $from['currency']),
            ...($input->has('received') ? ['received' => $input->money('received', $to['currency'])] : []),
            'occurred_on' => $input->text('date'),
            ...$input->only('description'),
        ])['data']);

        return $bankCard === null ? $card : BankCards::changed($card, $bankCard, BankCards::one($api, $to['id']));
    }
}
