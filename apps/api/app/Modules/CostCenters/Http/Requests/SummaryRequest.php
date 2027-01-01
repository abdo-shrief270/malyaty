<?php

namespace App\Modules\CostCenters\Http\Requests;

use App\Modules\Reports\Support\Period;
use Illuminate\Foundation\Http\FormRequest;

final class SummaryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'required_with:to', ...SaveAssetLogRequest::DAY],
            'to' => ['nullable', 'required_with:from', ...SaveAssetLogRequest::DAY, 'after_or_equal:from'],
        ];
    }

    /** Null for this year. */
    public function period(): ?Period
    {
        $data = $this->validated();

        return isset($data['from'], $data['to']) ? new Period($data['from'], $data['to']) : null;
    }
}
