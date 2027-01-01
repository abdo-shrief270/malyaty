<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\Categories\Support\SystemCategories;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;

/** What a card probably gives back for the open period: a part of what was bought, without bank fees and money that only changes hands. */
final class Cashback
{
    private const array FEES = [SystemCategories::BANK_FEES, SystemCategories::CARD_INTEREST, SystemCategories::CARD_LATE_FEE, SystemCategories::CARD_ANNUAL_FEE,
        SystemCategories::CASH_ADVANCE_FEE, SystemCategories::LOAN_INTEREST];

    public function __construct(private readonly SystemCategories $system) {}

    public function estimate(CardState $card): ?Money
    {
        if ($card->settings?->reward_type !== CreditCard::CASHBACK) {
            return null;
        }
        $bought = Transaction::query()->join('transaction_lines as l', 'l.transaction_id', '=', 'transactions.id')->leftJoin('categories as c', 'c.id', '=', 'l.category_id')
            ->where('transactions.account_id', $card->account->id)->where('transactions.status', Transaction::POSTED)->where('transactions.type', Transaction::EXPENSE)
            ->where('transactions.occurred_on', '>=', $card->openFrom)
            ->where(fn ($any) => $any->whereNull('c.system_key')->orWhereNotIn('c.system_key', [...self::FEES, ...$this->system->notCounted()]))
            ->toBase()->sum('l.amount');

        return $card->money(Percent::of((int) $bought, $card->settings->reward_rate));
    }
}
