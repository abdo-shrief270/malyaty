<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class SettleDue extends WriteTool
{
    /** What an invoice or a stage is by what is paid of its due: they follow it by themselves, also when the member may not see them. */
    private const array FOLLOWERS = [
        'invoice' => ['open' => 'sent', 'partial' => 'partial', 'settled' => 'paid'],
        'milestone' => ['open' => 'due', 'partial' => 'due', 'settled' => 'paid'],
    ];

    public function name(): string
    {
        return 'settle_due';
    }

    public function description(): string
    {
        return 'Prepares the payment, whole or in part, of money that was owed. It records the income or expense too, so do not call `record_transaction` for it.';
    }

    protected function permissions(): array
    {
        return ['dues.update'];
    }

    protected function fields(): array
    {
        return [
            'due_id' => self::text('From `list_dues`.'),
            'account_id' => self::text('The account it was paid into or from.'),
            'amount' => self::amount('How much of it was paid, in the currency of what is owed. All that is left when left out.'),
            'paid' => self::amount('What arrived in or left the account, in its currency. Only when that is another currency and the user says it.'),
            'category_id' => self::text('The category that fits, of the kind `income` for a receivable and `expense` for a payable.'),
            'date' => self::day('The day it was paid. Today when left out.'),
            'attach_photo' => ReceiptPhoto::field(),
        ];
    }

    protected function required(): array
    {
        return ['due_id', 'account_id'];
    }

    public function settle(array $input, string $today): array
    {
        return ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'dues/'.$input->id('due_id');
        $before = $api->get($path)['data'];
        $account = $api->get('accounts/'.$input->id('account_id'))['data'];
        $after = $api->ask('POST', $path.'/settle', [
            'account_id' => $account['id'],
            'occurred_on' => $input->text('date'),
            ...($input->has('amount') ? ['amount' => $input->money('amount', $before['amount']['currency'])] : []),
            ...($input->has('paid') ? ['paid' => $input->money('paid', $account['currency'])] : []),
            ...$input->only('category_id'),
        ])['data'];

        $known = array_column($before['payments'], 'id');
        $payment = array_first(array_filter($after['payments'], fn (array $one) => ! in_array($one['id'], $known, true)));
        $transaction = $api->get('transactions/'.$payment['transaction_id'])['data'];
        $isIn = $before['direction'] === 'receivable';
        $rest = $after['remaining'];

        $card = Card::of($isIn ? 'payment_received' : 'payment_made', $isIn ? 'arrow-down-left' : 'arrow-up-right')->for($after['title'])->amount($transaction['amount'], $isIn ? 1 : 0)
            ->row($isIn ? 'from' : 'to', $after['contact']['name'])
            ->row('for', $after['title'])
            ->row($isIn ? 'into' : 'from', $account['name'])
            ->row('category', TransactionCards::categories($transaction))
            ->row('date', $transaction['occurred_on'], 'date')
            ->row('still_owed', $rest['amount'] === 0 ? null : $rest, 'money')
            ->row('status', $transaction['status'] === 'posted' ? null : $transaction['status'], 'choice')
            ->links('due', $after['id']);
        $follower = self::FOLLOWERS[$before['kind']] ?? null;
        if ($follower !== null) {
            $card->change("status_of_{$before['kind']}", $follower[$before['status']] ?? null, $follower[$after['status']] ?? null, 'choice');
        }

        return ReceiptPhoto::attach($card, $input, $api, $transaction['id']);
    }
}
