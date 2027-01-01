<?php

namespace App\Modules\Analytics\Console;

use App\Modules\Analytics\Actions\PruneEvents;
use Illuminate\Console\Command;

final class PruneEventsCommand extends Command
{
    protected $signature = 'analytics:prune';

    protected $description = 'Remove the product events that are older than they are kept';

    public function handle(PruneEvents $prune): int
    {
        $this->components->info($prune->handle().' old event(s) removed.');

        return self::SUCCESS;
    }
}
