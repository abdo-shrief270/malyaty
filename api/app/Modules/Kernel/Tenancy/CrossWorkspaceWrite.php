<?php

namespace App\Modules\Kernel\Tenancy;

use LogicException;

/** A row was about to be written into a workspace other than the bound one. Always a bug in the caller. */
final class CrossWorkspaceWrite extends LogicException {}
