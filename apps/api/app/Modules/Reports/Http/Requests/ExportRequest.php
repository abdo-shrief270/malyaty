<?php

namespace App\Modules\Reports\Http\Requests;

use App\Modules\Reports\Files\Format;
use App\Modules\Reports\Files\ReportFiles;
use Illuminate\Validation\Rule;

final class ExportRequest extends ReportRequest
{
    public function rules(): array
    {
        $files = app(ReportFiles::class);
        $report = $this->input('report');

        return [
            'report' => ['required', Rule::in($files->keys())],
            'format' => ['required', Rule::enum(Format::class)],
            ...(in_array($report, $files->keys(), true) ? $files->get($report)->rules($this) : []),
        ];
    }

    public function asked(): Format
    {
        return Format::from($this->string('format')->toString());
    }
}
