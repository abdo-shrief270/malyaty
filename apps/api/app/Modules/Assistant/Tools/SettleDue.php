<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

final class SettleDue extends WriteTool
{
    /** What an invoice or a stage is by what is paid of its due: they follow it by themselves, also when the member may not see them. */
    private const array FOLLOWERS = [
        'invoice' => ['open' => 'sent', 'partial' => 'partial', 'settled' => 'paid'],
        'milestone' => ['open' => 'due', 'partial' => 'due', 'settled' => 'paid'],
    ];

    /** Money that only comes back, in a category of the API's that no report counts. With another one it would be income or spending. */
    private const array PAID_BACK = ['loan', 'shared_expense'];

    public function name(): string
    {
        return 'settle_due';
    }

    public function description(): string
    {
        return 'Prepares the payment, whole or in part, of money that was owed. It records the money in the account too, so do not call `record_transaction` for it. What is paid back of a loan or a shared cost counts as neither income nor spending.';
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
            'category_id' => self::text('The category that fits, of the kind `income` for a receivable and `expense` for a payable. Never for a `loan` or a `shared_expense`: the app has one for these.'),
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
        $isPaidBack = in_array($before['kind'], self::PAID_BACK, true);
        if ($isPaidBack && $input->has('category_id')) {
            throw Refusal::input('This is money that is paid back, which is neither income nor spending. Leave `category_id` out.');
        }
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
            // The transaction is hidden with its account. That so much was paid on that day is not.
            ->row('visibility', $transaction['visibility'] === 'private' ? 'owed_only' : null, 'choice')
            ->row('status', $transaction['status'] === 'posted' ? null : $transaction['status'], 'choice')
            ->links('due', $after['id']);
        $follower = self::FOLLOWERS[$before['kind']] ?? null;
        if ($follower !== null) {
            $card->change("status_of_{$before['kind']}", $follower[$before['status']] ?? null, $follower[$after['status']] ?? null, 'choice');
        }

        if ($isPaidBack) {
            $card->note($isIn ? 'paid_back_to_me' : 'paid_back_by_me');
        }

        return ReceiptPhoto::attach($card, $input, $api, $transaction['id']);
    }
}
