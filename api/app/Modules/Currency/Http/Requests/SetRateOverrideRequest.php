<?php

namespace App\Modules\Currency\Http\Requests;

use App\Modules\Currency\Http\Requests\Concerns\ReadsPairAndDay;
use App\Modules\Currency\Rules\TypedRate;
use App\Modules\Currency\Support\RateNumber;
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
            'rate' => ['bail', 'required', 'string', new TypedRate],
        ];
    }

    public function on(): string
    {
        return $this->string('on')->toString();
    }

    /** Eight decimals. */
    public function rate(): string
    {
        return (string) RateNumber::typed($this->string('rate')->toString());
    }
}
