<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/** A new one. What is owed of it is changed and paid back like every due, and it is cancelled with DeleteRecord. */
final class SaveLoan extends WriteTool
{
    public function name(): string
    {
        return 'save_loan';
    }

    public function description(): string
    {
        return 'Prepares money the user lent to somebody or borrowed from somebody: it leaves or comes into the account, and is owed until it is paid back with `settle_due`. It counts as neither spending nor income. Later its title, amount, day and notes are changed with `save_due`.';
    }

    protected function module(): string
    {
        return 'people_ledger';
    }

    protected function permissions(): array
    {
        return ['people_ledger.create'];
    }

    protected function fields(): array
    {
        return [
            'direction' => self::choice(['lent', 'borrowed'], '`lent` when the user gave the money, `borrowed` when they got it.'),
            'contact_id' => self::text('Who, from `list_contacts`. Prepare a new contact first when they are not there, and wait until it is saved.'),
            'amount' => self::amount('In the currency of the account when there is one.'),
            'account_id' => self::text('The account the money left or came into. When the user does not say, take the one they usually use, and say so in `say`. Leave it out only for an old loan whose money is in no balance here any more: then no balance changes.'),
            'currency' => self::text('ISO 4217 code, when there is no account. The base currency when left out.'),
            'title' => self::text('What it is for, when the user says it.'),
            'date' => self::day('The day the money moved, only with an account. Today when left out.'),
            'due_on' => self::day('When it should be paid back, when the user says it.'),
            'notes' => self::text('Only what the user wants noted.'),
            'attach_photo' => ReceiptPhoto::field(),
        ];
    }

    protected function required(): array
    {
        return ['direction', 'contact_id', 'amount'];
    }

    public function settle(array $input, string $today): array
    {
        $given = array_filter($input, fn (mixed $value) => $value !== null && $value !== '');

        return isset($given['account_id']) ? ['date' => $today, ...$given] : $given;
    }

    public function perform(ToolInput $input, InnerApi $api): Card
    {
        $account = $input->has('account_id') ? $api->get('accounts/'.$input->id('account_id'))['data'] : null;
        if ($account === null && ($input->has('date') || $input->has(ReceiptPhoto::MESSAGE))) {
            throw Refusal::input('`date` and `attach_photo` are about the money that moved, so they need `account_id`. Name it, or leave them out for an old loan.');
        }
        $currency = $input->text('currency') ?? $account['currency'] ?? $api->get('me/capabilities')['workspace']['base_currency'];
        $loan = $api->ask('POST', 'loans', [
            ...$input->only('direction', 'contact_id', 'title', 'due_on', 'notes'),
            'amount' => $input->money('amount', $currency),
            ...($account === null ? [] : ['account_id' => $account['id'], 'occurred_on' => $input->text('date')]),
        ])['data'];

        $isLent = $loan['direction'] === 'lent';
        $card = Card::of($loan['direction'], 'handshake')->for($loan['due']['contact']['name'])->amount($loan['due']['amount'], $isLent || $account === null ? 0 : 1)
            ->note($loan['direction'].($account === null ? '_before' : ''))->links('loan', $loan['id'])
            ->row($isLent ? 'to' : 'from', $loan['due']['contact']['name'])
            ->row($isLent ? 'from_account' : 'into_account', $loan['transaction']['account']['name'] ?? null)
            ->row('for', $loan['due']['title'])
            ->row('date', $loan['transaction']['occurred_on'] ?? null, 'date')
            ->row('pay_back_on', $loan['due']['due_on'], 'date')
            ->row('notes', $loan['due']['notes'])
            // The money is hidden with its account, the loan is not.
            ->row('visibility', match (true) {
                ($account['visibility'] ?? null) !== 'private' => null,
                $loan['due']['notes'] === null => 'owed_only',
                default => 'owed_and_notes',
            }, 'choice');

        return ReceiptPhoto::attach($card, $input, $api, $loan['transaction']['transaction_id'] ?? null);
    }
}
