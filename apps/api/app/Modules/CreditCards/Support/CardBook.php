<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What everything that writes rows of a card has in common. Whoever writes one holds the account first, and only one account in a database
 * transaction: that is the turn, and there is no other lock (README.md).
 */
final class CardBook
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /**
     * Holds the account until the transaction ends: no payment moves its balance, nobody hides, archives or deletes it, and no other settings,
     * statement or fee of this card is written meanwhile.
     *
     * @param  string|null  $userId  who has to see it. Null from a job, which reaches private ones too and tells nobody
     */
    public function hold(string $accountId, ?string $userId): ?Account
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A card is held only inside the transaction that writes its rows.');
        }

        return Account::query()->when($userId, fn ($query, string $id) => $query->visibleTo($id))->where('type', Account::CREDIT_CARD)->whereKey($accountId)->lock('for no key update')->first();
    }

    /**
     * Closes the statements whose day has come, also those of days that were missed. Without any it begins with the last statement day
     * that has passed.
     *
     * @param  Account  $account  held
     * @return list<CardStatement> the new ones
     */
    public function close(CreditCard $card, Account $account): array
    {
        $today = $this->rates->today();
        $last = CardStatement::query()->where('account_id', $account->id)->max('period_end_on');
        $end = $last === null ? CardDays::lastUpTo($today, $card->statement_day) : CardDays::firstAfter($last, $card->statement_day);
        if ($last === null && $end < $account->opening_on->toDateString()) {
            return [];
        }
        $start = CardDays::plus($last ?? CardDays::lastUpTo(CardDays::plus($end, -1), $card->statement_day), 1);

        $closed = [];
        while ($end <= $today) {
            $closed[] = CardStatement::query()->create([
                'account_id' => $account->id, 'currency' => $account->currency, 'period_start_on' => $start, 'period_end_on' => $end,
                'due_on' => CardDays::firstAfter($end, $card->due_day), 'min_payment_percent' => $card->min_payment_percent,
            ]);
            $start = CardDays::plus($end, 1);
            $end = CardDays::firstAfter($end, $card->statement_day);
        }

        return $closed;
    }

    /**
     * What the bank agreed on was corrected: the last statement, while it is not paid, has the new day to pay and the new least. The ones before it stay.
     *
     * @param  Account  $account  held
     */
    public function correct(CreditCard $card, Account $account): void
    {
        $last = CardStatement::query()->where('account_id', $account->id)->orderByDesc('period_end_on')->first();
        if ($last === null || $last->settled_balance_amount !== null) {
            return;
        }
        $last->fill(['due_on' => CardDays::firstAfter($last->period_end_on, $card->due_day), 'min_payment_percent' => $card->min_payment_percent]);
        if ($last->isDirty('due_on')) {
            // Said of another day.
            $last->due_announced_at = null;
        }
        $last->save();
    }

    /**
     * Remembers what the statements came to that are paid by now, and forgets it for those whose payment was taken back.
     *
     * @param  Account  $account  held
     * @return list<StatementState> of all its statements, the first one first
     */
    public function remember(Account $account): array
    {
        $statements = CardStatement::query()->where('account_id', $account->id)->orderBy('period_end_on')->get();
        $first = $statements->first();
        if ($first === null) {
            return [];
        }
        $ledger = CardLedger::read([$account->id => $first->period_end_on], $this->context)[$account->id];
        $states = [];
        foreach ($statements as $statement) {
            $state = $states[] = new StatementState($statement, $ledger, $this->rates->today());
            $isRemembered = $state->isSettled || $state->isOver();
            $statement->settled_balance_amount = $isRemembered ? $state->balance : null;
            $statement->settled_came_in_amount = $isRemembered ? $state->cameInBefore() : null;
            if ($statement->isDirty()) {
                $statement->save();
            }
        }

        return $states;
    }
}
