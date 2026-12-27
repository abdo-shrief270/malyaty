<?php

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AccountBalanceRequest extends FormRequest
{
    /** The bounds keep out years nobody means and PostgreSQL has no date for. What fits the account is for Support\BalanceOnDay. */
    public const array DAY = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['on' => ['sometimes', 'nullable', ...self::DAY]];
    }

    public function day(): ?string
    {
        return $this->validated('on');
    }
}
