<?php

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Actions\CloseExpiredImpersonations;
use Illuminate\Console\Command;

final class CloseExpiredImpersonationsCommand extends Command
{
    protected $signature = 'admin:close-expired-impersonations';

    protected $description = 'Close the impersonations whose time ran out, so each has its stop in the audit log';

    public function handle(CloseExpiredImpersonations $close): int
    {
        $this->components->info($close->handle().' impersonation(s) closed.');

        return self::SUCCESS;
    }
}
