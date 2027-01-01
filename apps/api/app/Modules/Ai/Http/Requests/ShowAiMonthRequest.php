<?php

namespace App\Modules\Ai\Http\Requests;

use App\Modules\Ai\Support\AiMonth;
use Illuminate\Foundation\Http\FormRequest;

final class ShowAiMonthRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['month' => ['bail', 'sometimes', 'string', 'date_format:Y-m', 'after_or_equal:2026-01', 'before_or_equal:'.AiMonth::current()->key]];
    }

    public function month(): AiMonth
    {
        return $this->has('month') ? AiMonth::of($this->string('month')->toString()) : AiMonth::current();
    }
}
