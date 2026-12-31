<?php

namespace App\Modules\Currency\Http\Requests;

use App\Modules\Currency\Http\Requests\Concerns\ReadsPairAndDay;
use Illuminate\Foundation\Http\FormRequest;

final class RemoveRateOverrideRequest extends FormRequest
{
    use ReadsPairAndDay;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['on' => ['required', ...$this->dayRules()], ...$this->pairRules()];
    }

    public function on(): string
    {
        return $this->string('on')->toString();
    }
}
