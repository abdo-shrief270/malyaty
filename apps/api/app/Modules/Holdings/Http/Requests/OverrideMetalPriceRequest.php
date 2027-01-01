<?php

namespace App\Modules\Holdings\Http\Requests;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OverrideMetalPriceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(ExchangeRates $rates, WorkspaceContext $context): array
    {
        return [
            'metal' => ['required', Rule::in(MetalPrice::METALS)],
            'karat' => ['required', 'bail', 'integer:strict', Rule::in($this->input('metal') === MetalPrice::SILVER ? [MetalPrice::PURE] : MetalPrice::KARATS)],
            'price_on' => ['filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.ExchangeRates::FIRST_DAY, 'before_or_equal:'.$rates->today()],
            'price_per_gram' => ['present', 'nullable', 'bail', new MoneyRule(allowZero: false)],
            // A price is multiplied with grams, and the product still has to be an amount.
            'price_per_gram.amount' => ['integer', 'max:'.intdiv(Holding::MAX_AMOUNT, 1000)],
            'price_per_gram.currency' => ['bail', 'string', Rule::in([$context->requireWorkspace()->baseCurrency()])],
        ];
    }

    public function price(): ?Money
    {
        $price = $this->validated('price_per_gram');

        return $price === null ? null : Money::fromArray($price);
    }
}
