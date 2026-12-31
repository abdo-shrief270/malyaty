<?php

namespace App\Modules\Budgets\Http\Requests;

use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\Month;
use App\Modules\Budgets\Support\Refused;
use App\Modules\Currency\Support\ExchangeRates;
use Illuminate\Foundation\Http\FormRequest;

/** A request about one month, the current one when it names none. */
class MonthRequest extends FormRequest
{
    /** How far ahead somebody can plan. */
    private const int MONTHS_AHEAD = 12;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['month' => ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m']];
    }

    public function month(): string
    {
        $current = app(BudgetBook::class)->month();
        // From the address: the body may not say another one.
        $month = $this->validated('month') ?? $current;
        if ($month < Month::of(ExchangeRates::FIRST_DAY) || $month > Month::plus($current, self::MONTHS_AHEAD)) {
            throw Refused::field('month', 'month_out_of_range');
        }

        return $month;
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return [...$this->all(), 'month' => $this->query('month')];
    }
}
