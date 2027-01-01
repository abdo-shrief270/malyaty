<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Support\OpenDebt;
use Illuminate\Database\Eloquent\Collection;

/** Reads the cards somebody sees. A card is seen with its account, so every way in here goes through `visibleTo`. */
final class Cards
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates, private readonly OpenDebt $debt) {}

    /** The account of a card for the acting member, or the 404 of everything else. An archived one too. */
    public function account(string $id): Account
    {
        return Account::query()->visibleTo((string) $this->context->userId())->where('type', Account::CREDIT_CARD)->findOrFail($id);
    }

    /**
     * Those a member sees, in the order of the accounts, without the archived ones.
     *
     * @return list<CardState>
     */
    public function visibleTo(string $userId): array
    {
        return $this->of(Account::query()->visibleTo($userId)->where('type', Account::CREDIT_CARD)->where('is_archived', false)->orderBy('sort')->orderBy('id')->get());
    }

    public function one(Account $account): CardState
    {
        return $this->of(new Collection([$account]))[0];
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return list<CardState>
     */
    private function of(Collection $accounts): array
    {
        $ids = array_values($accounts->modelKeys());
        $today = $this->rates->today();
        $settings = CreditCard::query()->whereIn('account_id', $ids)->get()->keyBy('account_id');
        $statements = CardStatement::query()->whereIn('account_id', $ids)
            ->where(fn ($any) => $any->whereNull('settled_balance_amount')
                ->orWhereNotExists(fn ($later) => $later->from('card_statements as later')->whereColumn('later.account_id', 'card_statements.account_id')->whereColumn('later.period_end_on', '>', 'card_statements.period_end_on')))
            ->orderBy('period_end_on')->get()->groupBy('account_id');

        $open = $since = [];
        foreach ($accounts as $account) {
            $open[$account->id] = self::openPeriod($account, $settings->get($account->id), $statements->get($account->id)?->last(), $today);
            $since[$account->id] = $statements->get($account->id)?->first()->period_end_on ?? CardDays::plus($open[$account->id][0], -1);
        }
        $ledgers = CardLedger::read($since, $this->context);
        $kept = $this->debt->keptOnCards($ids);

        return array_values($accounts->map(fn (Account $account): CardState => new CardState(
            $account,
            $settings->get($account->id),
            array_values(($statements->get($account->id) ?? new Collection)->map(fn (CardStatement $one) => new StatementState($one, $ledgers[$account->id], $today))->all()),
            $ledgers[$account->id],
            $kept[$account->id] ?? 0,
            ...$open[$account->id],
        ))->all());
    }

    /**
     * @return array{string, string} the day after the last statement and the day of the next one. Today twice without settings
     */
    private static function openPeriod(Account $account, ?CreditCard $card, ?CardStatement $last, string $today): array
    {
        if ($card === null) {
            return [$today, $today];
        }
        if ($last !== null) {
            return [CardDays::plus($last->period_end_on, 1), CardDays::firstAfter($last->period_end_on, $card->statement_day)];
        }
        // The account was opened after the last statement day.
        $closesOn = CardDays::firstAfter(CardDays::plus(max($today, $account->opening_on->toDateString()), -1), $card->statement_day);

        return [CardDays::plus(CardDays::lastUpTo(CardDays::plus($closesOn, -1), $card->statement_day), 1), $closesOn];
    }
}
