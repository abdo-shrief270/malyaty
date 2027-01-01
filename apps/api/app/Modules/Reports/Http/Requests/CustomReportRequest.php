<?php

namespace App\Modules\Reports\Http\Requests;

use App\Modules\Reports\Files\CustomReportFile;
use App\Modules\Reports\Support\CustomQuestion;

/** Also of the reports with an address of their own, whose route says what they show. */
final class CustomReportRequest extends ReportRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge($this->route()->defaults ?? []);
    }

    public function rules(): array
    {
        return app(CustomReportFile::class)->rules($this);
    }

    public function question(): CustomQuestion
    {
        return CustomQuestion::from($this->validated(), $this->period());
    }
}
