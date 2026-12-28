<?php

namespace App\Modules\Transactions\Support;

/** An account whose balance is not its opening balance plus what is posted in it. Amounts in minor units, with all digits. */
final readonly class BalanceDrift
{
    /**
     * @param  numeric-string  $difference  what the balance is short of; negative when it has too much
     */
    public function __construct(public string $accountId, public string $currency, public string $difference, public bool $isRepaired = false) {}
}
