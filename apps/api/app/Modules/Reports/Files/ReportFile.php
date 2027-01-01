<?php

namespace App\Modules\Reports\Files;

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Reports\Http\Requests\ReportRequest;

/** A report that can be saved as a file. Registered with ReportFiles. */
interface ReportFile
{
    /**
     * What the report is asked with, in the body of `POST /reports/export`.
     *
     * @return array<string, mixed>
     */
    public function rules(ReportRequest $request): array;

    /**
     * The question as it is kept until the file is made, complete: a period that was left out is fixed here. Asked again before the file is made and
     * before it is given away, with what question() made, because a right, a module or an account can be gone by then.
     *
     * @param  array<string, mixed>  $data  that has passed the rules, or what this has made
     * @return array<string, mixed>
     *
     * @throws ApiException when the acting member may not have it
     */
    public function question(array $data): array;

    /**
     * In the language of the app and with the rights of the acting member.
     *
     * @param  array<string, mixed>  $question
     * @param  int  $most  lines
     */
    public function table(array $question, int $most): ReportTable;

    /**
     * Without an ending, in letters that every system can save.
     *
     * @param  array<string, mixed>  $question
     */
    public function name(array $question): string;
}
