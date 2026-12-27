<?php

namespace App\Modules\Reports\Http\Requests;

final class TrendRequest extends ReportRequest
{
    public function rules(): array
    {
        return [...parent::rules(), ...self::intervalRules(), ...self::filterRules(['type', 'account_id', 'contact_id', 'tag_id', 'category_id'])];
    }
}
