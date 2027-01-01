<?php

namespace App\Modules\CreditCards\Contributors;

use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\CardDays;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\CreditCards\Support\CardState;
use App\Modules\CreditCards\Support\StatementState;
use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Forecast\Contributors\TransactionsContributor;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\ManyRows;

/**
 * What is to pay for each card: the last statement, and those to come as far as anybody knows them. README.md, "In the forecast", says what is in which.
 * A card without settings has no day to pay, so nothing is said of it.
 */
final class StatementsContributor implements ForecastContributor
{
    public function __construct(private readonly Cards $cards) {}

    public function permission(): string
    {
        return 'credit_cards.view';
    }

    public function movements(Window $window): iterable
    {
        $cards = $this->cards->visibleTo($window->userId);
        $ids = array_map(fn (CardState $card): string => $card->account->id, $cards);
        if ($ids === []) {
            return;
        }
        // By card, and for what is bought by day.
        $bought = $paid = [];
        $waiting = TransactionsContributor::waiting($window)->whereIn('account_id', $ids)->toBase()->get(['account_id', 'occurred_on', 'direction', 'amount']);
        foreach ($waiting as $one) {
            if ($one->direction === Transaction::IN) {
                $paid[$one->account_id] = ($paid[$one->account_id] ?? 0) + $one->amount;
            } else {
                $bought[$one->account_id][$one->occurred_on] = ($bought[$one->account_id][$one->occurred_on] ?? 0) + $one->amount;
            }
        }
        $planned = ManyRows::read(fn () => ScheduledOccurrence::query()->visibleTo($window->userId)->unrecorded()->expected()->where('scheduled_occurrences.due_on', '<=', $window->until)
            ->join('scheduled_items as item', 'item.id', '=', 'scheduled_occurrences.scheduled_item_id')->whereIn('item.account_id', $ids)
            ->toBase()->get(['item.account_id', 'scheduled_occurrences.due_on', 'scheduled_occurrences.direction', 'scheduled_occurrences.amount']));
        foreach ($planned as $one) {
            $bought[$one->account_id][$one->due_on] = ($bought[$one->account_id][$one->due_on] ?? 0) + ($one->direction === ScheduledItem::INFLOW ? -$one->amount : $one->amount);
        }
        foreach ($cards as $card) {
            if ($card->settings !== null) {
                yield from $this->of($card, $card->settings, $bought[$card->account->id] ?? [], $paid[$card->account->id] ?? 0, $window);
            }
        }
    }

    /**
     * @param  array<string, int>  $bought  what goes on the card, by day
     * @param  int  $paid  what waits to come onto it. Like any payment it is for the oldest statement, and it is a movement of its own already
     * @return iterable<Movement>
     */
    private function of(CardState $card, CreditCard $settings, array $bought, int $paid, Window $window): iterable
    {
        $toPay = $card->toPay();
        $left = $toPay->left ?? 0;
        $since = $card->owed() - $left;
        if ($toPay !== null) {
            $pay = self::pay($left, $paid, $toPay->minimum - $toPay->paid, $window);
            if ($pay > 0 && $toPay->statement->due_on <= $window->until) {
                yield $this->movement($card, $toPay->statement->due_on, $pay, isEstimate: false);
            }
        }
        // What was not paid of it is in the next one.
        $owed = $left + $since;
        $closesOn = $card->closesOn;
        ksort($bought);
        while (($dueOn = CardDays::firstAfter($closesOn, $settings->due_day)) <= $window->until) {
            foreach ($bought as $day => $amount) {
                if ($day > $closesOn) {
                    break;
                }
                $owed += $amount;
                unset($bought[$day]);
            }
            $pay = self::pay($owed, $paid, StatementState::least(max($owed, 0), $settings->min_payment_percent), $window);
            if ($pay > 0) {
                yield $this->movement($card, $dueOn, $pay, isEstimate: true);
            }
            $closesOn = CardDays::firstAfter($closesOn, $settings->statement_day);
        }
    }

    /**
     * What is paid of a statement besides what waits already. Takes both off.
     *
     * @param  int  $least  that it asks for
     */
    private static function pay(int &$owed, int &$paid, int $least, Window $window): int
    {
        $covered = min($paid, max($owed, 0));
        $paid -= $covered;
        $owed -= $covered;
        $pay = max($window->cardInFull ? $owed : min($least - $covered, $owed), 0);
        $owed -= $pay;

        return $pay;
    }

    private function movement(CardState $card, string $on, int $amount, bool $isEstimate): Movement
    {
        // Nobody knows yet from which account.
        return new Movement(
            plannedOn: $on, amount: $card->money(-$amount), group: Movement::CARD, kind: 'card_statement', record: ['credit_card', $card->account->id],
            title: $card->account->name, isEstimate: $isEstimate,
        );
    }
}
