<?php

namespace App\Modules\Currency\Support;

use App\Modules\Currency\Models\ExchangeRate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Finds the bound workspace's override for a pair on a day, in either direction, for a change to it. Two changes of
 * the same one at once take turns: there may be no row yet to lock, so the lock is on the name of the pair. It lasts
 * to the end of the transaction, which the caller opens.
 */
final class OverrideLock
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function find(string $on, string $base, string $quote): ?ExchangeRate
    {
        $workspaceId = $this->context->requireId('Changing an exchange rate');
        $name = implode('|', ['exchange_rates', $workspaceId, $on, min($base, $quote), max($base, $quote)]);
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$name]);

        return ExchangeRate::query()
            ->where('rate_on', $on)
            ->whereIn('base', [$base, $quote])
            ->whereIn('quote', [$base, $quote])
            ->first();
    }
}
