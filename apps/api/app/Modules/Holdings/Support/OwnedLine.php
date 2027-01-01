<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Money\Money;

/** All the money in accounts, or the holdings of one type. */
final readonly class OwnedLine
{
    public const string ACCOUNTS = 'accounts';

    /**
     * @param  Holding|null  $holding  when it is the only one of its type
     */
    public function __construct(public string $kind, public int $count, public Money $amount, public ?Holding $holding = null) {}
}
