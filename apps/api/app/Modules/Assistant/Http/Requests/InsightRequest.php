<?php

namespace App\Modules\Assistant\Http\Requests;

use App\Modules\Currency\Support\ExchangeRates;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** Which month. Months are those of the workspace's timezone. */
final class InsightRequest extends FormRequest
{
    private const int MONTHS_BACK = 24;

    /** Until this day the month before is worth more than the one that has just begun. */
    private const int LAST_DAY_OF_LOOKING_BACK = 10;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['month' => [$this->isMethod('POST') ? 'required' : 'nullable', 'bail', 'string', 'date_format:Y-m', $this->inReach(...)]];
    }

    public function month(): string
    {
        $month = $this->validated('month');
        $today = self::today();

        return is_string($month) ? $month : ($today->day <= self::LAST_DAY_OF_LOOKING_BACK ? $today->subMonthNoOverflow() : $today)->format('Y-m');
    }

    private function inReach(string $attribute, string $value, Closure $fail): void
    {
        [$from, $to] = [self::today()->subMonthsNoOverflow(self::MONTHS_BACK)->format('Y-m'), self::today()->format('Y-m')];
        if ($value < $from || $value > $to) {
            $fail(__('assistant::errors.insight_month', ['from' => $from, 'to' => $to]));
        }
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(app(ExchangeRates::class)->today());
    }
}
