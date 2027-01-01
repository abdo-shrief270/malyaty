<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Kernel\Money\Money;

/** One thing that can count for zakat or be taken off. Made by Wealth. */
final readonly class Item
{
    public const string ACCOUNT = 'account';

    public const string HOLDING = 'holding';

    public const string DUE = 'due';

    /** A loan or something paid in instalments. */
    public const string SCHEDULED = 'scheduled_item';

    public const array TYPES = [self::ACCOUNT, self::HOLDING, self::DUE, self::SCHEDULED];

    /**
     * @param  string  $kind  the type of the account or the holding, the direction of the due, or the kind of the scheduled item
     * @param  string  $group  the line of the estimate it is in
     * @param  string  $currency  its own
     * @param  Money|null  $amount  not below zero, in the currency of the workspace; null without a rate or a price
     * @param  bool  $isDeducted  it is owed
     */
    public function __construct(
        public string $type,
        public string $id,
        public string $name,
        public string $kind,
        public string $group,
        public string $currency,
        public ?Money $amount,
        public bool $isDeducted,
        public bool $byDefault,
        public bool $counts,
        public bool $hasPrice = true,
        public ?string $person = null,
        public ?string $dueOn = null,
        public ?string $grams = null,
        public ?int $karat = null,
    ) {}
}
