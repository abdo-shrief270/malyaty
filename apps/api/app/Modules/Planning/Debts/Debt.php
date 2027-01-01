<?php

namespace App\Modules\Planning\Debts;

/**
 * One thing that is owed, and how it is paid when nobody pays more than it asks for. Amounts are minor units of `currency`.
 *
 * It is a card, which has CardTerms, or it has payments with a day. With neither, only extra money reaches it.
 */
final readonly class Debt
{
    /**
     * @param  array{type: string, id: string}  $record
     * @param  array{percent: string, per: string, method: string|null}|null  $rate  as it was agreed
     * @param  numeric-string  $cost  percent a year of what is owed, to compare one debt with another
     * @param  int  $monthly  what is free each month when it is paid, from its first payment on
     * @param  list<array{left: int, interest: int, on: string}>  $payments  the first day first. `left` is what is owed before it when nothing extra is paid, so what it pays off is the difference to the next
     * @param  bool  $onWhatIsLeft  whether paying early lowers the interest of each payment, and not only of those that do not come any more
     * @param  int  $fee  that is paid with the first payment in any case
     */
    public function __construct(
        public string $kind,
        public array $record,
        public string $name,
        public string $currency,
        public int $left,
        public ?string $contactName = null,
        public ?array $rate = null,
        public string $cost = '0',
        public int $monthly = 0,
        public ?CardTerms $card = null,
        public array $payments = [],
        public bool $onWhatIsLeft = false,
        public int $fee = 0,
    ) {}

    public function isCharged(): bool
    {
        return bccomp($this->cost, '0', 6) === 1;
    }

    /** Whether each pound that is paid early saves interest. On a loan with interest on the whole only the last one does, when nothing is left. */
    public function savesWithEach(): bool
    {
        return $this->isCharged() && ($this->card !== null || $this->onWhatIsLeft);
    }

    /** The day of the first payment it asks for, which may be over. */
    public function startsOn(): ?string
    {
        return $this->card->from ?? $this->payments[0]['on'] ?? null;
    }

    /** @return array<string, int> everything in it that is an amount */
    public function amounts(): array
    {
        $amounts = ['left' => $this->left, 'monthly' => $this->monthly, 'fee' => $this->fee];
        if ($this->card !== null) {
            $amounts += ['minimum' => $this->card->minimum, 'least' => $this->card->least, 'paid' => $this->card->paid, 'since' => $this->card->since];
        }
        foreach ($this->payments as $at => $payment) {
            $amounts += ["left {$at}" => $payment['left'], "interest {$at}" => $payment['interest']];
        }

        return $amounts;
    }

    /**
     * The same in another currency. What each payment pays off still adds up to what is owed, because it is the difference between two amounts.
     *
     * @param  array<string, int>  $amounts  as amounts() has them
     */
    public function in(string $currency, array $amounts): self
    {
        return clone($this, [
            'currency' => $currency, 'left' => $amounts['left'], 'monthly' => $amounts['monthly'], 'fee' => $amounts['fee'],
            'card' => $this->card === null ? null : $this->card->with($amounts['minimum'], $amounts['least'], $amounts['paid'], $amounts['since']),
            'payments' => array_map(fn (int $at, array $payment): array => ['left' => $amounts["left {$at}"], 'interest' => $amounts["interest {$at}"], 'on' => $payment['on']], array_keys($this->payments), $this->payments),
        ]);
    }
}
