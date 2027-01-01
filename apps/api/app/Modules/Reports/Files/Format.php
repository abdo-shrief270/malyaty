<?php

namespace App\Modules\Reports\Files;

/** What a report can be saved as. The value is the ending of the file. */
enum Format: string
{
    case Pdf = 'pdf';
    case Xlsx = 'xlsx';
    case Csv = 'csv';

    public function mime(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::Csv => 'text/csv; charset=UTF-8',
        };
    }

    /** How many lines one holds. What is beyond them is in one line: nobody reads a PDF of a hundred pages. */
    public function lines(): int
    {
        return $this === self::Pdf ? 1000 : 10000;
    }
}
