<?php

namespace App\Modules\Planning\Debts;

use App\Modules\Contacts\Models\Due;
use App\Modules\CreditCards\Support\CardDays;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\CreditCards\Support\CardState;
use App\Modules\CreditCards\Support\Percent;
use App\Modules\CreditCards\Support\StatementState;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\LoanParts;
use App\Modules\Scheduled\Support\OpenDebt;

/** The debts of the modules below this one and of CreditCards, each as its own module works it out. */
final class Sources
{
    /** Dues that are money owed to somebody, and not the bill of a vendor or the claim of a colleague. */
    private const array DUES = [Due::LOAN => 'borrowed', Due::OTHER => 'other'];

    public function __construct(private readonly Cards $cards, private readonly OpenDebt $openDebt) {}

    /**
     * What is owed on each card. What is kept on it for instalments is not: see scheduled().
     *
     * @return list<Debt>
     */
    public function cards(string $userId): array
    {
        return array_map(function (CardState $card): Debt {
            $settings = $card->settings;
            $terms = null;
            if ($settings !== null) {
                $toPay = $card->toPay();
                $terms = new CardTerms(
                    $settings->monthly_interest_rate, $settings->min_payment_percent, $toPay->minimum ?? StatementState::least($card->owed(), $settings->min_payment_percent),
                    $toPay->statement->due_on ?? CardDays::firstAfter($card->closesOn, $settings->due_day), $toPay->paid ?? 0, $toPay === null ? 0 : $card->owed() - $toPay->left,
                );
            }

            return new Debt(
                'card', ['type' => 'credit_card', 'id' => $card->account->id], $card->account->name, $card->account->currency, $card->owed(),
                rate: $settings === null ? null : ['percent' => Percent::text($settings->monthly_interest_rate), 'per' => 'month', 'method' => null],
                cost: $settings === null ? '0' : bcmul($settings->monthly_interest_rate, '12', 6), monthly: $terms->least ?? 0, card: $terms,
            );
        }, array_values(array_filter($this->cards->visibleTo($userId), fn (CardState $card): bool => $card->owed() > 0)));
    }

    /**
     * Loans and instalments, those on a card too.
     *
     * @return list<Debt>
     */
    public function scheduled(string $userId): array
    {
        return array_map(function (array $one): Debt {
            [$item, $left, $payments, $amount] = [$one['item'], 0, [], 0];
            foreach (array_reverse($one['payments']) as $payment) {
                $left += $payment['principal'];
                $amount = $payment['principal'] + $payment['interest'];
                $payments[] = ['left' => $left, 'interest' => $payment['interest'], 'on' => $payment['on']];
            }
            $payments = array_reverse($payments);
            // The only interest of instalments on a card is the fee of the bank, with the first payment. It is paid in any case: see SettleEarly.
            $fee = $item->kind === ScheduledItem::CARD_INSTALLMENT ? array_sum(array_column($payments, 'interest')) : 0;
            if ($fee > 0) {
                $payments = array_map(fn (array $payment): array => [...$payment, 'interest' => 0], $payments);
            }
            [$part, $ofYear] = $item->schedule()->partOfYear();

            return new Debt(
                $item->kind, ['type' => 'scheduled_item', 'id' => $item->id], $item->title, $item->currency, $left,
                rate: $item->annual_rate === null ? null : ['percent' => Percent::text($item->annual_rate), 'per' => 'year', 'method' => $item->rate_method],
                cost: $item->rate_method === LoanParts::FLAT ? self::costOfFlat($payments, $part, $ofYear) : $item->annual_rate ?? '0',
                monthly: (int) bcdiv(bcmul((string) ($amount - $fee), (string) $ofYear), (string) ($part * 12)),
                payments: $payments, onWhatIsLeft: $item->rate_method === LoanParts::REDUCING, fee: $fee,
            );
        }, $this->openDebt->payments($userId));
    }

    /**
     * Money owed to people. Shared by everybody who holds `dues.view`, as the dues are.
     *
     * @return list<Debt>
     */
    public function dues(): array
    {
        return array_values(Due::query()->outstanding()->where('direction', Due::PAYABLE)->whereIn('kind', array_keys(self::DUES))->with('contact')->orderBy('id')->get()
            ->map(function (Due $due): Debt {
                $left = $due->remaining()->amount;

                return new Debt(
                    self::DUES[$due->kind], ['type' => 'due', 'id' => $due->id], $due->title, $due->currency, $left, $due->contact->name,
                    payments: $due->due_on === null ? [] : [['left' => $left, 'interest' => 0, 'on' => $due->due_on]],
                );
            })->all());
    }

    /**
     * What a loan with interest on the whole really costs: the percentage it has is of money that was paid back long ago. All interest that is still to come, by what
     * is owed while it does.
     *
     * @param  list<array{left: int, interest: int, on: string}>  $payments
     * @return numeric-string
     */
    private static function costOfFlat(array $payments, int $part, int $ofYear): string
    {
        $interest = $left = '0';
        foreach ($payments as $payment) {
            [$interest, $left] = [bcadd($interest, (string) $payment['interest']), bcadd($left, (string) $payment['left'])];
        }

        return bcdiv(bcmul($interest, (string) (100 * $ofYear)), bcmul($left, (string) $part), 6);
    }
}
