<?php

namespace App\Modules\CostCenters\Http\Requests;

use App\Modules\CostCenters\Models\AssetLog;
use Illuminate\Foundation\Http\FormRequest;

final class CompleteAssetReminderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'done_on' => ['filled', ...SaveAssetLogRequest::DAY],
            'odometer' => ['filled', 'bail', 'integer:strict', 'min:0', 'max:'.AssetLog::MAX_ODOMETER],
        ];
    }
}
