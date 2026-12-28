<?php

namespace App\Modules\Kernel\Money;

use InvalidArgumentException;
use JsonSerializable;

/**
 * An amount in minor units with its ISO 4217 currency (CLAUDE.md rule 3). Integers only: no floats ever enter or
 * leave this class. Over the API it is `{ "amount": 125050, "currency": "EGP" }`.
 */
final readonly class Money implements JsonSerializable
{
    public function __construct(public int $amount, public string $currency)
    {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException("[{$currency}] is not an ISO 4217 currency code.");
        }
    }

    public static function of(int $amount, string $currency): self
    {
        return new self($amount, $currency);
    }

    public static function zero(string $currency): self
    {
        return new self(0, $currency);
    }

    /**
     * From the API shape. Rejects anything but an integer amount, so a float such as 12.5 never becomes money.
     */
    public static function fromArray(mixed $value): self
    {
        if (! is_array($value) || ! is_int($value['amount'] ?? null) || ! is_string($value['currency'] ?? null)) {
            throw new InvalidArgumentException('Money must be { amount: integer in minor units, currency: ISO 4217 code }.');
        }

        return new self($value['amount'], $value['currency']);
    }

    public function plus(self $other): self
    {
        return new self($this->amount + $this->sameCurrency($other)->amount, $this->currency);
    }

    public function minus(self $other): self
    {
        return new self($this->amount - $this->sameCurrency($other)->amount, $this->currency);
    }

    public function negated(): self
    {
        return new self(-$this->amount, $this->currency);
    }

    public function absolute(): self
    {
        return new self(abs($this->amount), $this->currency);
    }

    public function times(int $factor): self
    {
        return new self($this->amount * $factor, $this->currency);
    }

    /**
     * A share of the amount as a ratio of two integers, rounded half away from zero: 2.5% is ratio(25, 1000).
     */
    public function ratio(int $numerator, int $denominator): self
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('A ratio cannot have a zero denominator.');
        }

        return new self(self::roundedInt(bcdiv(bcmul((string) $this->amount, (string) $numerator), (string) $denominator, 4)), $this->currency);
    }

    /**
     * Splits the amount into parts by integer weights without losing a minor unit: the remainder goes to the first
     * parts, one unit each. allocate(1, 1, 1) of 100 gives 34, 33, 33.
     *
     * @return list<self>
     */
    public function allocate(int ...$weights): array
    {
        if ($weights === [] || min($weights) < 0 || max($weights) === 0) {
            throw new InvalidArgumentException('Allocation needs non-negative weights with a positive sum.');
        }

        // Weights are often amounts themselves: their sum and the products pass 64 bits long before the shares do.
        $total = array_reduce($weights, fn (string $sum, int $weight) => bcadd($sum, (string) $weight, 0), '0');
        $sign = $this->amount < 0 ? -1 : 1;
        $absolute = abs($this->amount);
        $shares = array_map(fn (int $weight) => (int) bcdiv(bcmul((string) $absolute, (string) $weight, 0), $total, 0), $weights);
        $remainder = $absolute - array_sum($shares);

        foreach ($shares as $index => $share) {
            if ($remainder === 0) {
                break;
            }
            if ($weights[$index] > 0) {
                $shares[$index] = $share + 1;
                $remainder--;
            }
        }

        return array_values(array_map(fn (int $share) => new self($sign * $share, $this->currency), $shares));
    }

    /**
     * Converts with a decimal rate given as a string ("48.25000000": one unit of this currency in the target
     * currency). The minor-unit exponents come from `currencies.minor_unit` (EGP 2, KWD 3, JPY 0).
     */
    public function convert(string $toCurrency, string $rate, int $fromMinorUnit, int $toMinorUnit): self
    {
        if (! is_numeric($rate) || preg_match('/^\d+(\.\d+)?$/', $rate) !== 1 || bccomp($rate, '0', 12) !== 1) {
            throw new InvalidArgumentException("[{$rate}] is not a positive decimal exchange rate.");
        }

        $product = bcmul((string) $this->amount, $rate, 12);
        $shift = $toMinorUnit - $fromMinorUnit;
        $scaled = $shift >= 0
            ? bcmul($product, bcpow('10', (string) $shift), 12)
            : bcdiv($product, bcpow('10', (string) -$shift), 12);

        return new self(self::roundedInt($scaled), $toCurrency);
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    public function equals(self $other): bool
    {
        return $this->amount === $other->amount && $this->currency === $other->currency;
    }

    /** -1, 0 or 1, like the spaceship operator. */
    public function compare(self $other): int
    {
        return $this->amount <=> $this->sameCurrency($other)->amount;
    }

    /**
     * @return array{amount: int, currency: string}
     */
    public function toArray(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    /**
     * @return array{amount: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private function sameCurrency(self $other): self
    {
        if ($other->currency !== $this->currency) {
            throw new InvalidArgumentException("Cannot combine {$this->currency} with {$other->currency}; convert first.");
        }

        return $other;
    }

    /**
     * Rounds a decimal string half away from zero to an integer.
     *
     * @param  numeric-string  $decimal
     */
    private static function roundedInt(string $decimal): int
    {
        $rounded = str_starts_with($decimal, '-') ? bcsub($decimal, '0.5', 0) : bcadd($decimal, '0.5', 0);

        return (int) $rounded;
    }
}
