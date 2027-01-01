<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;

/**
 * What the bank has probably added to a card. Nothing is recorded by itself. That one is recorded is known from its transaction, by the
 * `source_ref`: once for each statement and kind, and a fee a year, until that transaction is cancelled.
 *
 * @phpstan-type Suggestion array{kind: string, statement_id: string|null, amount: Money, ref: string}
 */
final class Suggestions
{
    public const string LATE_FEE = 'late_fee';

    public const string INTEREST = 'interest';

    public const string ANNUAL_FEE = 'annual_fee';

    /** The system category of each kind. */
    public const array CATEGORIES = [
        self::LATE_FEE => SystemCategories::CARD_LATE_FEE,
        self::INTEREST => SystemCategories::CARD_INTEREST,
        self::ANNUAL_FEE => SystemCategories::CARD_ANNUAL_FEE,
    ];

    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /**
     * @param  Account  $account  of a card, that went through `visibleTo`
     * @return list<Suggestion>
     */
    public function of(Account $account): array
    {
        $card = CreditCard::query()->where('account_id', $account->id)->first();
        if ($card === null || $account->is_archived) {
            return [];
        }
        $today = $this->rates->today();
        $found = $this->ofStatement($account, $card, $today);
        if ($card->annual_fee->isPositive() && $card->annual_fee_month === (int) substr($today, 5, 2)) {
            $found[] = ['kind' => self::ANNUAL_FEE, 'statement_id' => null, 'amount' => $card->annual_fee, 'ref' => 'card:'.self::ANNUAL_FEE.":{$account->id}:".substr($today, 0, 4)];
        }
        $recorded = $found === [] ? [] : Transaction::query()->where('source', Transaction::MANUAL)->whereIn('source_ref', array_column($found, 'ref'))
            ->where('status', '<>', Transaction::VOID)->pluck('source_ref')->all();

        return array_values(array_filter($found, fn (array $one): bool => ! in_array($one['ref'], $recorded, true)));
    }

    /**
     * For the last statement whose day to pay has passed: what was there on that day counts, not what was paid since.
     *
     * @return list<Suggestion>
     */
    private function ofStatement(Account $account, CreditCard $card, string $today): array
    {
        $statement = CardStatement::query()->where('account_id', $account->id)->where('due_on', '<', $today)->orderByDesc('period_end_on')->first();
        if ($statement === null) {
            return [];
        }
        $ledger = CardLedger::read([$account->id => $statement->period_end_on], $this->context)[$account->id];
        $state = new StatementState($statement, $ledger, $today);
        $inTime = $ledger->cameIn($statement->period_end_on, $statement->due_on);
        $left = max($state->balance, 0) - $inTime;

        $found = [];
        $interest = $left <= 0 ? 0 : Percent::of($left, $card->monthly_interest_rate);
        foreach ([
            self::LATE_FEE => $left > 0 && $inTime < $state->minimum ? $card->late_fee->amount : 0,
            self::INTEREST => $interest,
        ] as $kind => $amount) {
            if ($amount > 0) {
                $found[] = ['kind' => $kind, 'statement_id' => $statement->id, 'amount' => Money::of($amount, $account->currency), 'ref' => "card:{$kind}:{$statement->id}"];
            }
        }

        return $found;
    }
}
