<?php

namespace App\Modules\Kernel\Money;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Reads and writes a Money attribute over two columns: `<name>_amount` (bigint, minor units) and a currency column.
 *
 *     protected function casts(): array {
 *         return ['opening_balance' => MoneyCast::class];             // opening_balance_amount + currency
 *         return ['price' => MoneyCast::class.':price_amount,price_currency'];
 *     }
 *
 * @implements CastsAttributes<Money|null, mixed>
 */
final class MoneyCast implements CastsAttributes
{
    public function __construct(private readonly ?string $amountColumn = null, private readonly string $currencyColumn = 'currency') {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        $amount = $attributes[$this->amountColumn ?? $key.'_amount'] ?? null;
        $currency = $attributes[$this->currencyColumn] ?? null;

        return $amount === null || ! is_string($currency) ? null : new Money((int) $amount, $currency);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, int|string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        $amountColumn = $this->amountColumn ?? $key.'_amount';

        if ($value === null) {
            return [$amountColumn => null];
        }
        if (! $value instanceof Money) {
            throw new InvalidArgumentException("[{$key}] takes a Money value object.");
        }

        return [$amountColumn => $value->amount, $this->currencyColumn => $value->currency];
    }
}
