<?php

namespace App\Modules\Reports\Http\Requests;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Reports\Support\Interval;
use App\Modules\Reports\Support\Period;
use App\Modules\Transactions\Models\Transaction;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What the reports have in common: the period, and how each other parameter looks. */
abstract class ReportRequest extends FormRequest
{
    private const string FIRST_DAY = '1900-01-01';

    private const string LAST_DAY = '2200-12-31';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->periodRules();
    }

    /**
     * @return array<string, mixed>
     */
    final public function periodRules(): array
    {
        $day = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.self::FIRST_DAY, 'before_or_equal:'.self::LAST_DAY];

        return [
            'from' => ['nullable', 'required_with:to', ...$day],
            'to' => ['nullable', 'required_with:from', ...$day, 'after_or_equal:from', $this->notTooLong(...)],
        ];
    }

    public function period(): Period
    {
        $from = $this->text('from');
        $to = $this->text('to');

        return $from !== null && $to !== null ? new Period($from, $to) : Period::month(app(ExchangeRates::class)->today());
    }

    public function by(): Interval
    {
        return Interval::from($this->text('interval') ?? Interval::Month->value);
    }

    /** Income or expense: a parameter of by-category, which is about one of them, and a filter of the trend. */
    public function type(): ?string
    {
        return $this->text('type') ?? $this->text('filter.type');
    }

    /**
     * @return array{account_id: string|null, contact_id: string|null, tag_id: string|null, category_id: string|null}
     */
    public function ids(): array
    {
        return [
            'account_id' => $this->text('filter.account_id'),
            'contact_id' => $this->text('filter.contact_id'),
            'tag_id' => $this->text('filter.tag_id'),
            'category_id' => $this->text('filter.category_id'),
        ];
    }

    /**
     * What a list does with a filter it does not know, this does too: nothing. One that another report has is refused,
     * because the numbers would not be what was asked for.
     *
     * @param  list<string>  $has  which of the filters this report has
     * @return array<string, mixed>
     */
    public static function filterRules(array $has): array
    {
        $id = ['nullable', 'bail', 'string', 'ulid'];
        $rules = ['type' => self::typeRules(), 'account_id' => $id, 'contact_id' => $id, 'tag_id' => $id, 'category_id' => $id];

        $filters = ['filter' => ['nullable', 'array']];
        foreach ($rules as $filter => $rule) {
            $filters["filter.{$filter}"] = in_array($filter, $has, true) ? $rule : ['prohibited'];
        }

        return $filters;
    }

    /**
     * @return list<mixed>
     */
    protected static function typeRules(): array
    {
        return ['nullable', Rule::in([Transaction::INCOME, Transaction::EXPENSE])];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function intervalRules(): array
    {
        return ['interval' => ['nullable', Rule::enum(Interval::class)]];
    }

    private function text(string $field): ?string
    {
        $value = $this->validated($field);

        return is_string($value) ? $value : null;
    }

    private function notTooLong(string $attribute, mixed $value, Closure $fail): void
    {
        $from = $this->input('from');
        // Its own rules say what is wrong with a day that is none.
        if (is_string($from) && Period::isDay($from) && $value > Period::lastDayFrom($from)) {
            $fail(__('reports::errors.period_too_long', ['years' => Period::MAX_YEARS]));
        }
    }
}
