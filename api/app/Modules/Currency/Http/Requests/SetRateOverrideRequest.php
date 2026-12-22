<?php

namespace App\Modules\Currency\Http\Requests;

use App\Modules\Currency\Http\Requests\Concerns\ReadsPairAndDay;
use App\Modules\Currency\Support\RateNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class SetRateOverrideRequest extends FormRequest
{
    use ReadsPairAndDay;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'on' => ['required', ...$this->dayRules()],
            ...$this->pairRules(),
            // A string: a JSON number would have been a float before it got here.
            'rate' => ['bail', 'required', 'string', self::usableRate(...)],
        ];
    }

    public function on(): string
    {
        return $this->string('on')->toString();
    }

    /** Eight decimals. */
    public function rate(): string
    {
        return (string) RateNumber::normalise($this->string('rate')->toString());
    }

    private static function usableRate(string $attribute, mixed $value, Closure $fail): void
    {
        // More decimals than are kept are refused, not rounded away behind the user's back.
        if (! is_string($value) || preg_match('/^\d{1,9}(\.\d{1,8})?\z/', $value) !== 1 || RateNumber::normalise($value) === null) {
            $fail(__('multi_currency::errors.rate_invalid'));
        }
    }
}
