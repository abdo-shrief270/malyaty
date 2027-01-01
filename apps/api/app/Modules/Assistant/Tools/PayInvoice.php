<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class PayInvoice extends WriteTool
{
    public function name(): string
    {
        return 'pay_invoice';
    }

    public function description(): string
    {
        return 'Prepares noting that a client paid an issued invoice, whole or in part. It records the income in the account too, so call neither `record_transaction` nor `settle_due` for it.';
    }

    protected function module(): string
    {
        return 'invoicing';
    }

    protected function permissions(): array
    {
        return ['invoicing.update'];
    }

    protected function fields(): array
    {
        return [
            'invoice_id' => self::text('From `list_invoices`.'),
            'account_id' => self::text('The account it was paid into.'),
            'amount' => self::amount('How much of it was paid, in the currency of the invoice. All that is left when left out.'),
            'paid' => self::amount('What arrived in the account, in its currency. Only when that is another currency and the user says it.'),
            'category_id' => self::text('The income category that fits.'),
            'date' => self::day('The day it was paid. Today when left out.'),
        ];
    }

    protected function required(): array
    {
        return ['invoice_id', 'account_id'];
    }

    public function settle(array $input, string $today): array
    {
        return ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'invoices/'.$input->id('invoice_id');
        $before = $api->get($path)['data'];
        $account = $api->get('accounts/'.$input->id('account_id'))['data'];
        $answer = $api->ask('POST', $path.'/pay', [
            'account_id' => $account['id'],
            'occurred_on' => $input->text('date'),
            ...($input->has('amount') ? ['amount' => $input->money('amount', $before['currency'])] : []),
            ...($input->has('paid') ? ['paid' => $input->money('paid', $account['currency'])] : []),
            ...$input->only('category_id'),
        ]);
        $after = $answer['data'];
        $payment = array_column($after['payments'], null, 'id')[$answer['meta']['payment_id']];
        $transaction = $api->get('transactions/'.$payment['transaction_id'])['data'];

        return Card::of('payment_received', 'arrow-down-left')->for($after['number'])->amount($transaction['amount'], 1)->note('income_recorded')->links('invoice', $after['id'])
            ->row('from', $after['contact']['name'])
            ->row('invoice', $after['number'])
            ->row('into', $account['name'])
            ->row('category', TransactionCards::categories($transaction))
            ->row('date', $transaction['occurred_on'], 'date')
            ->change('invoice_status', $before['status'], $after['status'], 'choice')
            ->row('still_owed', $after['remaining']['amount'] === 0 ? null : $after['remaining'], 'money')
            ->row('visibility', $transaction['visibility'] === 'private' ? 'paid_only' : null, 'choice')
            ->row('status', $transaction['status'] === 'posted' ? null : $transaction['status'], 'choice');
    }
}
