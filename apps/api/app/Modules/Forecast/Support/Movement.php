<?php

namespace App\Modules\Forecast\Support;

use App\Modules\Kernel\Money\Money;

/** Money that is expected to move on a day. A ForecastContributor makes it, and Support\Ahead adds what it is worth and whether it counts. */
final readonly class Movement
{
    public const string INCOME = 'income';

    public const string BILLS = 'bills';

    public const string CARD = 'card';

    public const string GAMEYA = 'gameya';

    /** Loans and what is paid in instalments. */
    public const string LOANS = 'loans';

    public const string DUES = 'dues';

    public const string GOALS = 'goals';

    /** A transaction that waits and belongs to nothing else. */
    public const string WAITING = 'waiting';

    /** In the order in which they are shown. */
    public const array GROUPS = [self::INCOME, self::BILLS, self::CARD, self::GAMEYA, self::LOANS, self::DUES, self::GOALS, self::WAITING];

    /**
     * @param  string  $plannedOn  Y-m-d. What was meant for a day before today counts today: see on()
     * @param  Money  $amount  in its own currency: above zero when it comes in, below when it goes out
     * @param  string  $kind  more exactly than the group
     * @param  array{string, string}  $record  the type and id of what it comes from
     * @param  string|null  $accountId  the account it moves in, null when that is open. One in an account that does not count is shown and not counted
     * @param  bool  $isPayday  a salary or other income that repeats, until which the money has to last
     * @param  string|null  $transferId  both sides of a transfer have the same
     * @param  bool  $isSetAside  money that stays where it is and is not to be spent, such as what was put in for a goal. It counts and is in no list: see Outlook::coming()
     * @param  int|null  $worth  the amount in the base currency, null without a rate
     */
    public function __construct(
        public string $plannedOn,
        public Money $amount,
        public string $group,
        public string $kind,
        public array $record,
        public ?string $title = null,
        public ?string $accountId = null,
        public ?string $contactId = null,
        public ?string $contactName = null,
        public ?string $itemId = null,
        public ?string $occurrenceId = null,
        public ?string $transferId = null,
        public bool $isEstimate = false,
        public bool $isPayday = false,
        public bool $isSetAside = false,
        public ?int $worth = null,
        public bool $counts = false,
    ) {}

    public function on(string $today): string
    {
        return max($this->plannedOn, $today);
    }

    public function comesIn(): bool
    {
        return $this->amount->isPositive();
    }

    public function valued(?int $worth, bool $counts): self
    {
        return clone($this, ['worth' => $worth, 'counts' => $counts]);
    }

    /** The same with another amount, which has the direction of the old one. */
    public function withAmount(Money $amount, int $worth): self
    {
        $sign = $this->comesIn() ? 1 : -1;

        return clone($this, ['amount' => $amount->times($sign), 'worth' => $worth * $sign]);
    }
}
