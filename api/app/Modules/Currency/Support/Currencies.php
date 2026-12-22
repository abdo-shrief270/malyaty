<?php

namespace App\Modules\Currency\Support;

use App\Modules\Currency\Models\Currency;
use App\Modules\Kernel\Http\Errors\ApiException;

/**
 * The currencies an amount can be in, read once per request or job. For every module, also while `multi_currency`
 * is off.
 */
final class Currencies
{
    /** @var array<string, Currency>|null */
    private ?array $byCode = null;

    /**
     * @return array<string, Currency> by code, in the order of the codes
     */
    public function all(): array
    {
        return $this->byCode ??= Currency::query()->orderBy('code')->get()->keyBy('code')->all();
    }

    public function exists(string $code): bool
    {
        return isset($this->all()[$code]);
    }

    /** The number of decimals of an amount in minor units: EGP 2, KWD 3, JPY 0. */
    public function minorUnit(string $code): int
    {
        $currency = $this->all()[$code]
            ?? throw ApiException::unprocessable('currency_unknown', __('multi_currency::errors.currency_unknown'), ['currency' => $code]);

        return $currency->minor_unit;
    }
}
