<?php

namespace App\Modules\Admin\Support;

/** What an entry of the admin audit log is about, for a module that uses AdminAudit with something of its own. */
final readonly class AuditSubject
{
    /** @param  string  $type  one of AdminAudit::SUBJECTS */
    public function __construct(public string $type, public string $id, public string $label) {}
}
