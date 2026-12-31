<?php

namespace App\Modules\Projects\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

/** Its milestones have no policy of their own: whoever may change the project may change them. */
final class ProjectPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'projects';
    }
}
