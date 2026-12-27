<?php

namespace App\Modules\Reports\Http\Requests;

final class ByCategoryRequest extends ReportRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'type' => self::typeRules(), ...self::filterRules(['account_id', 'contact_id', 'tag_id', 'category_id'])];
    }
}
