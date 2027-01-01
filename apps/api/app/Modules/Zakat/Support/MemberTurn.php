<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Two changes of one member's zakat take turns until the transaction ends: there may be no row yet to lock. It comes after accounts and
 * transactions, and nothing is locked after it but the zakat itself.
 */
final class MemberTurn
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function take(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["zakat:{$this->context->requireId('Changing zakat')}:{$this->context->userId()}"]);
    }
}
