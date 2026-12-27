<?php

namespace App\Modules\Reports\Http\Requests;

final class TrendRequest extends ReportRequest
{
    public function rules(): array
    {
        return [...parent::rules(), ...self::intervalRules(), ...self::filterRules()];
    }
}
