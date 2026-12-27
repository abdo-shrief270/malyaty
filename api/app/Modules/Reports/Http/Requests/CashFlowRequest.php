<?php

namespace App\Modules\Reports\Http\Requests;

final class CashFlowRequest extends ReportRequest
{
    public function rules(): array
    {
        // A balance belongs to a whole account, so the others make no sense here.
        return [...parent::rules(), ...self::intervalRules(), ...self::filterRules(['account_id'])];
    }
}
