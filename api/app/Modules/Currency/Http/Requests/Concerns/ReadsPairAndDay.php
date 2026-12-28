<?php

namespace App\Modules\Currency\Http\Requests\Concerns;

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The day and the pair of currencies a request is about.
 *
 * @mixin FormRequest
 */
trait ReadsPairAndDay
{
    /**
     * A day up to today in the workspace's timezone: nobody knows a rate of tomorrow.
     *
     * @return list<string>
     */
    private function dayRules(): array
    {
        return ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.ExchangeRates::FIRST_DAY, 'before_or_equal:'.app(ExchangeRates::class)->today()];
    }

    /**
     * Two currencies, one of them the base currency of the workspace: nothing else is listed or converted to, so the
     * rate of another pair would be set and never seen.
     *
     * @return array<string, list<mixed>>
     */
    private function pairRules(): array
    {
        return [
            'base' => ['bail', 'required', 'string', new KnownCurrency],
            'quote' => ['bail', 'required', 'string', new KnownCurrency, 'different:base', $this->againstBaseCurrency(...)],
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

    private function againstBaseCurrency(string $attribute, mixed $value, Closure $fail): void
    {
        $currency = app(WorkspaceContext::class)->requireWorkspace()->baseCurrency();
        if (! in_array($currency, [$value, $this->input('base')], true)) {
            $fail((string) __('multi_currency::errors.base_currency_required', ['currency' => $currency]));
        }
    }
}
