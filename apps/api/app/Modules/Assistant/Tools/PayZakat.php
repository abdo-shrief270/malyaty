<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/** That zakat was paid: an expense, which everybody sees who sees its account. RemoveTransaction takes it back. */
final class PayZakat extends WriteTool
{
    public function name(): string
    {
        return 'pay_zakat';
    }

    public function description(): string
    {
        return 'Prepares recording that the user paid their zakat, all that is left or a part. It records the expense too, so do not call `record_transaction` for it. The zakat of the year has to be kept first, with `save_zakat`. An account without `is_private` shows the others here that they paid: say so in `say`.';
    }

    protected function module(): string
    {
        return 'zakat';
    }

    protected function permissions(): array
    {
        return ['zakat.create'];
    }

    public function isOffered(WorkspaceContext $context, WorkspaceEntitlements $entitlements): bool
    {
        return parent::isOffered($context, $entitlements) && $context->can('transactions.create');
    }

    protected function fields(): array
    {
        return [
            'account_id' => self::text('The account it was paid from.'),
            'amount' => self::amount('How much, in the currency of the account. All that is left when left out, which needs the base currency.'),
            'date' => self::day('The day it was paid. Today when left out.'),
            'year_id' => self::text('From `show_zakat` with `years`, for another year than the one of now.'),
        ];
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function settle(array $input, string $today): array
    {
        return ['date' => $today, ...array_filter($input, fn (mixed $value) => $value !== null && $value !== '')];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $id = $input->optionalId('year_id');
        $before = $id === null ? $api->get('zakat')['data']['calculation'] : ZakatCards::years($api)[$id] ?? null;
        if ($before === null) {
            throw Refusal::input($id === null ? 'No zakat is kept for this year. Prepare `save_zakat` with `keep` first, and this once that is saved.' : '`year_id` is not one of the `years` of `show_zakat`.');
        }
        $account = $api->get('accounts/'.$input->id('account_id'))['data'];
        $after = $api->ask('POST', "zakat/calculations/{$before['id']}/pay", [
            'account_id' => $account['id'], 'occurred_on' => $input->text('date'),
            ...($input->has('amount') ? ['amount' => $input->money('amount', $account['currency'])] : []),
        ])['data'];

        $known = array_column($before['payments'], 'id');
        $payment = array_find($after['payments'], fn (array $one): bool => ! in_array($one['id'], $known, true));
        $transaction = $api->get("transactions/{$payment['transaction_id']}")['data'];

        return Card::of('pay_zakat', ZakatCards::ICON)->for(TransactionCards::categories($transaction))->amount($transaction['amount'])->note('zakat_payment')->links('zakat', $after['id'])
            ->row('from', $transaction['account']['name'])
            ->row('category', TransactionCards::categories($transaction))
            ->row('date', $transaction['occurred_on'], 'date')
            ->row('zakat_left', $after['left'], 'money', $before['left'] === $after['left'] ? null : $before['left'])
            ->row('visibility', $transaction['visibility'] === 'private' ? 'private' : 'zakat_paid', 'choice')
            ->row('status', $transaction['status'] === 'posted' ? null : $transaction['status'], 'choice');
    }
}
