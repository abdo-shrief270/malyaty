<?php

namespace App\Modules\Reports\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** One at a time in a workspace: asking for a file, and taking files back. Until the end of the transaction. */
final class ExportTurns
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function take(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['exports:'.$this->context->requireId('Files of reports')]);
    }
}
