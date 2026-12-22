<?php

namespace App\Modules\Currency\Http\Requests\Concerns;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Support\ExchangeRates;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The day and the pair of currencies a request is about.
 *
 * @mixin FormRequest
 */
trait ReadsPairAndDay
{
    /** Older days have no rates worth asking for, and a mistyped year is caught. */
    public const string FIRST_DAY = '2000-01-01';

    /**
     * A day up to today in the workspace's timezone: nobody knows a rate of tomorrow.
     *
     * @return list<string>
     */
    private function dayRules(): array
    {
        return ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.self::FIRST_DAY, 'before_or_equal:'.app(ExchangeRates::class)->today()];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function pairRules(): array
    {
        return [
            'base' => ['bail', 'required', 'string', self::currency(...)],
            'quote' => ['bail', 'required', 'string', self::currency(...), 'different:base'],
        ];
    }

    public function base(): string
    {
        return $this->string('base')->toString();
    }

    public function quote(): string
    {
        return $this->string('quote')->toString();
    }

    private static function currency(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! app(Currencies::class)->exists($value)) {
            $fail(__('multi_currency::errors.currency_unknown'));
        }
    }
}
