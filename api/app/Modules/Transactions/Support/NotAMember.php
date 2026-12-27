<?php

namespace App\Modules\Transactions\Support;

use RuntimeException;

/** A job wants to record for somebody who is no active member of the workspace, see OnBehalfOf. */
final class NotAMember extends RuntimeException
{
    public function __construct(public readonly string $userId, public readonly string $workspaceId)
    {
        parent::__construct("The user [{$userId}] is not an active member of the workspace [{$workspaceId}].");
    }
}
