<?php

namespace App\Modules\Calendar\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ShowCalendarRequest extends FormRequest
{
    /** Two months, and the days around them that a page of a calendar shows. */
    public const int MOST_DAYS = 62;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $day = ['required', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

        return ['from' => $day, 'to' => [...$day, 'after_or_equal:from']];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->day('from')->diffInDays($this->day('to')) >= self::MOST_DAYS) {
                $validator->errors()->add('to', __('calendar::errors.too_many_days', ['most' => self::MOST_DAYS]));
            }
        }];
    }

    private function day(string $field): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->query($field), 'UTC');
    }
}
