<?php

namespace App\Modules\Reports\Http\Requests;

final class ByCategoryRequest extends ReportRequest
{
    public function rules(): array
    {
        return [...parent::rules(), ...self::filterRules()];
    }
}
