<?php

namespace App\Modules\Attachments\Tests\Fixtures\Policies;

use App\Modules\Kernel\Policies\ModulePolicy;

final class RecordPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'fx_records';
    }
}
