<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use LogicException;

/**
 * Puts what a request or a job says into a transaction, new or not, and holds every rule about how its fields fit
 * together. Nothing is stored here; TransactionBook does that. One method for an income or an expense, one for the two
 * sides of a transfer. Both run inside the transaction that writes the rows.
 *
 * @phpstan-type TypedRate array{rate: string, per: string}
 * @phpstan-type LineData array{id?: string, category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}
 * @phpstan-type EntryData array{type?: string, account_id?: string, amount?: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, lines?: list<LineData>, fx_typed?: TypedRate|null, visibility?: string}
 * @phpstan-type TransferData array{from_account_id?: string, to_account_id?: string, amount?: Money, received?: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, fx_typed?: TypedRate|null, visibility?: string}
 */
final class EntryAssembler
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly EntryAccounts $accounts,
        private readonly EntryContacts $contacts,
        private readonly Dimensions $dimensions,
        private readonly BaseAmounts $baseAmounts,
        private readonly LineAssembler $lines,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * @param  EntryData  $data  only what changes; a new one needs `type`, `account_id` and `amount`
     */
    public function entry(Transaction $transaction, array $data): void
    {
        $type = $data['type'] ?? $transaction->type;
        if (! in_array($type, [Transaction::INCOME, Transaction::EXPENSE], true)) {
            throw new LogicException("[{$type}] is not an income or an expense.");
        }
        $transaction->fill(['type' => $type, 'direction' => $type === Transaction::INCOME ? Transaction::IN : Transaction::OUT]);

        $accountId = $data['account_id'] ?? $transaction->account_id;
        $isMoved = $accountId !== $transaction->account_id;
        $account = $isMoved ? $this->accounts->one($accountId) : null;
        $currency = $account === null ? $transaction->currency : $account->currency;
        $amount = self::amount($data['amount'] ?? ($transaction->exists ? $transaction->amount : null), $currency, 'amount');
        $day = $this->day($transaction, $data['occurred_on'] ?? null);

        $this->baseAmounts->give($transaction, $amount, $day, array_key_exists('fx_typed', $data) ? $data['fx_typed'] : false);
        $this->place($transaction, $account, $data['visibility'] ?? null);
        $transaction->occurred_on = $day;
        $this->details([$transaction], $data);
        $this->lines->give($transaction, $data['lines'] ?? null);
    }

    /**
     * @param  Transaction  $out  the outgoing side
     * @param  Transaction  $in  the other one; both are new or neither
     * @param  TransferData  $data  only what changes; a new one needs `from_account_id`, `to_account_id` and `amount`
     */
    public function transfer(Transaction $out, Transaction $in, array $data): void
    {
        $wanted = ['from_account_id' => $data['from_account_id'] ?? $out->account_id, 'to_account_id' => $data['to_account_id'] ?? $in->account_id];
        if ($wanted['from_account_id'] === $wanted['to_account_id']) {
            throw Refused::field('to_account_id', 'transfer_to_itself');
        }
        $current = $out->exists ? [$out->account_id, $in->account_id] : [];
        $moved = array_diff_assoc($wanted, $out->exists ? ['from_account_id' => $out->account_id, 'to_account_id' => $in->account_id] : []);
        $accounts = $moved === [] ? [] : $this->accounts->many($moved, $current);
        $from = $accounts['from_account_id'] ?? null;
        $to = $accounts['to_account_id'] ?? null;

        $fromCurrency = $from === null ? $out->currency : $from->currency;
        $toCurrency = $to === null ? $in->currency : $to->currency;
        if ($out->exists && ($wanted['from_account_id'] === $in->account_id || $wanted['to_account_id'] === $out->account_id)) {
            // Each side keeps its files and its history. Where they are not for the same people, an account that changes
            // sides would show the others what belongs to the private one.
            $after = [$from === null ? $out->visibility : $from->visibility, $to === null ? $in->visibility : $to->visibility];
            if ($out->visibility !== $in->visibility || $after[0] !== $after[1]) {
                throw Refused::field($wanted['from_account_id'] === $in->account_id ? 'from_account_id' : 'to_account_id', 'transfer_not_turned');
            }
        }
        $sent = self::amount($data['amount'] ?? ($out->exists ? $out->amount : null), $fromCurrency, 'amount');
        if ($fromCurrency === $toCurrency) {
            $received = $data['received'] ?? $sent;
            if (! $received->equals($sent)) {
                throw Refused::field('received', 'received_is_amount');
            }
        } else {
            // What was received in the same currency until now is no answer to what arrives in another one.
            $stays = $in->exists && $in->currency === $toCurrency && $out->currency === $fromCurrency;
            $received = self::amount($data['received'] ?? ($stays ? $in->amount : throw Refused::field('received', 'received_needed')), $toCurrency, 'received');
        }
        $day = $this->day($out, $data['occurred_on'] ?? null);

        $this->baseAmounts->giveBoth($out, $in, $sent, $received, $day, array_key_exists('fx_typed', $data) ? $data['fx_typed'] : false);
        foreach ([[$out, $from, Transaction::OUT], [$in, $to, Transaction::IN]] as [$side, $account, $direction]) {
            $side->fill(['type' => Transaction::TRANSFER, 'direction' => $direction, 'occurred_on' => $day]);
            $this->place($side, $account, $data['visibility'] ?? null);
            LineAssembler::giveWhole($side);
        }
        $this->details([$out, $in], $data);
    }

    /**
     * The rate of the day for one that is about to be posted, see BaseAmounts::refresh().
     */
    public function refreshRate(Transaction $transaction): void
    {
        $sides = TransactionBook::sidesOf($transaction);
        if ($transaction->isTransfer()) {
            $this->baseAmounts->refresh($sides->firstOrFail('direction', Transaction::OUT), $sides->firstOrFail('direction', Transaction::IN));
        } else {
            $this->baseAmounts->refresh($transaction);
        }
        foreach ($sides as $side) {
            LineAssembler::shareAgain($side);
        }
    }

    /** A posted transaction has happened. One that is planned waits as a draft or pending. */
    public function ensureHasHappened(Transaction $transaction): void
    {
        if ($transaction->occurred_on > $this->rates->today()) {
            throw Refused::field('occurred_on', 'posted_in_the_future');
        }
    }

    /**
     * @param  Account|null  $account  the new one, or null when it stays where it is
     */
    private function place(Transaction $transaction, ?Account $account, ?string $visibility): void
    {
        if ($account === null) {
            AccountVisibility::check($transaction->visibility, $visibility);

            return;
        }
        $transaction->account_id = $account->id;
        AccountVisibility::give($transaction, $account, $visibility, $this->context->userId());
    }

    /**
     * What both sides of a transfer have in common.
     *
     * @param  non-empty-list<Transaction>  $sides
     * @param  EntryData|TransferData  $data
     */
    private function details(array $sides, array $data): void
    {
        $current = $sides[0];
        if (isset($data['contact_id']) && $data['contact_id'] !== $current->contact_id) {
            $this->contacts->one($data['contact_id']);
        }
        if (isset($data['branch_id']) && $data['branch_id'] !== $current->branch_id) {
            $this->dimensions->hold('branch_id', ['branch_id' => $data['branch_id']], $current->branch_id === null ? [] : [$current->branch_id]);
        }
        if (isset($data['description'])) {
            // A client is told that it is too long. A job has nobody to tell.
            $data['description'] = mb_substr($data['description'], 0, Transaction::MAX_DESCRIPTION);
        }
        foreach (['description', 'contact_id', 'branch_id'] as $column) {
            if (array_key_exists($column, $data)) {
                foreach ($sides as $side) {
                    $side->setAttribute($column, $data[$column]);
                }
            }
        }
    }

    private function day(Transaction $transaction, ?string $day): string
    {
        return $day ?? ($transaction->exists ? $transaction->occurred_on : $this->rates->today());
    }

    private static function amount(?Money $amount, string $currency, string $field): Money
    {
        return match (true) {
            $amount === null => throw new LogicException("A new transaction needs `{$field}`."),
            $amount->currency !== $currency => throw Refused::field($field, 'amount_of_other_currency', ['currency' => $currency]),
            ! $amount->isPositive() || $amount->amount > Transaction::MAX_AMOUNT => throw Refused::field($field, 'amount_out_of_range'),
            default => $amount,
        };
    }
}
