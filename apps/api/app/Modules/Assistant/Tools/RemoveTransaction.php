<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\ToolInput;

final class RemoveTransaction extends WriteTool
{
    public function name(): string
    {
        return 'remove_transaction';
    }

    public function description(): string
    {
        return 'Prepares taking a saved transaction out of the balances. It stays in the list, marked as cancelled; a draft is deleted.';
    }

    protected function permissions(): array
    {
        return ['transactions.delete'];
    }

    protected function fields(): array
    {
        return ['transaction_id' => self::text('From `find_transactions`.'), 'reason' => self::text('Why, in a few words, in the language of the user. When they did not say, that it was entered by mistake. They see it before they approve.')];
    }

    protected function required(): array
    {
        return ['transaction_id', 'reason'];
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $path = 'transactions/'.$input->id('transaction_id');
        $transaction = $api->get($path)['data'];
        $isDraft = $transaction['status'] === 'draft';
        // Only from a posted one something can be put aside. It leaves the goal with it.
        $goals = $transaction['status'] === 'posted' ? GoalCards::all($api) : [];
        $zakat = $transaction['type'] === 'expense' ? ZakatCards::years($api) : [];
        $isDraft ? $api->ask('DELETE', $path) : $api->ask('POST', $path.'/void', $input->only('reason'));

        $usedBy = $transaction['in_use_by']['module'] ?? null;
        // A payment of a loan or of instalments. One that only waited is skipped, and one that counted is open again, as the day of a salary,
        // of a bill and of a gam'eya is, which nothing holds.
        $paysDue = $usedBy === 'contacts' || ($usedBy === 'scheduled' && $transaction['status'] === 'posted');

        $card = Card::of("remove_{$transaction['type']}", 'x')->for(TransactionCards::summary($transaction))->amount($transaction['amount'])
            ->danger(match (true) {
                $isDraft => 'gone',
                $paysDue => 'owed_again',
                $usedBy === 'scheduled' => 'payment_skipped',
                $transaction['source'] === 'scheduled' && $transaction['status'] === 'posted' => 'planned_again',
                default => 'stays_cancelled',
            })
            ->row('what', $transaction['description'] ?? TransactionCards::categories($transaction));
        if ($transaction['type'] === 'transfer') {
            [$from, $to] = TransactionCards::ends($transaction);
            $card->row('from', $from)->row('into', $to);
        } else {
            $card->row($transaction['type'] === 'income' ? 'into' : 'from', $transaction['account']['name']);
        }

        $card->row('asset', AssetCards::of($transaction, $api))->row('contact', $transaction['contact']['name'] ?? null)->row('date', $transaction['occurred_on'], 'date')
            ->row('reason', $isDraft ? null : $input->text('reason'));

        return ZakatCards::changed(GoalCards::changed($card, $goals, $api), $zakat, $api);
    }
}
