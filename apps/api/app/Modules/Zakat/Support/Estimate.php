<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Holdings\Support\GramPrice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Zakat\Models\ZakatProfile;

/** What the zakat of a member would be today. Made by Estimator. */
final readonly class Estimate
{
    /** The part that is due, as a ratio: 2.5% of a hijri year and 2.577% of a gregorian one, which is eleven days longer. */
    private const array RATES = [ZakatProfile::HIJRI => [25, 1000], ZakatProfile::GREGORIAN => [2577, 100000]];

    /** The same in percent, for reading. */
    public const array PERCENT = [ZakatProfile::HIJRI => '2.5', ZakatProfile::GREGORIAN => '2.577'];

    /**
     * @param  list<Group>  $counted
     * @param  list<Group>  $deducted
     * @param  Money  $zakatable  the first less the second, never below zero
     * @param  GramPrice|null  $price  of a gram of the metal of the nisab
     * @param  Money|null  $nisab  null without a price
     * @param  list<string>  $missing  currencies of things that count and cannot be converted
     * @param  list<Item>  $withoutPrice  gold that counts and has no price
     */
    public function __construct(
        public ZakatProfile $profile,
        public array $counted,
        public array $deducted,
        public Money $zakatable,
        public ?GramPrice $price,
        public ?Money $nisab,
        public array $missing,
        public array $withoutPrice,
    ) {}

    public function isDue(): ?bool
    {
        return $this->nisab === null ? null : $this->zakatable->compare($this->nisab) >= 0;
    }

    /** Zero below the nisab, and null while nobody knows where that is. */
    public function due(): ?Money
    {
        return match ($this->isDue()) {
            null => null,
            true => $this->zakatable->ratio(...self::RATES[$this->profile->calendar]),
            false => Money::zero($this->zakatable->currency),
        };
    }
}
