<?php

namespace App\Modules\Kernel\Tenancy;

use LogicException;

/** A tenant table was read or written before a workspace was bound. Always a bug in the caller. */
final class NoWorkspaceBound extends LogicException
{
    public function __construct(string $what = 'This operation')
    {
        parent::__construct("{$what} needs a workspace, and none is bound. Bind one with WorkspaceContext (the `workspace` middleware does it for requests).");
    }
}
