<?php

namespace App\Modules\Reports\Http\Requests;

final class CashFlowRequest extends ReportRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            ...self::intervalRules(),
            // A balance belongs to a whole account. Leaving the others out silently would show numbers nobody asked for.
            ...array_fill_keys(array_keys(self::filterRules()), ['prohibited']),
            'account_id' => self::filterRules()['account_id'],
        ];
    }
}
