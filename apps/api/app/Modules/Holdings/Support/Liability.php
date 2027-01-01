<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Kernel\Money\Money;

/** Something another module knows to be owed. See Liabilities. */
final readonly class Liability
{
    /**
     * @param  string  $id  of the record in that module
     * @param  array<string, Money>  $owed  what was still owed at the end of each day that was asked for, above zero; a day without is nothing
     * @param  string|null  $dueOn  the next day to pay, Y-m-d
     * @param  int|null  $paymentsLeft  of something paid in instalments
     */
    public function __construct(public string $id, public string $name, public array $owed, public ?string $dueOn = null, public ?int $paymentsLeft = null) {}
}
