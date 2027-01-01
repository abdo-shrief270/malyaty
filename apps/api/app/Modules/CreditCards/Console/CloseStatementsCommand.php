<?php

namespace App\Modules\CreditCards\Console;

use App\Modules\CreditCards\Jobs\CloseCardStatements;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Scheduled every hour: queues the daily job for the workspaces with cards where the new day has just begun. */
final class CloseStatementsCommand extends Command
{
    protected $signature = 'cards:close {--all : Every workspace with cards now, whatever its time of day}';

    protected $description = 'Close the credit card statements whose day has come';

    public function handle(WorkspaceContext $context): int
    {
        $hour = (int) config('credit_cards.hour');
        $withCards = $context->withoutTenancy(fn () => CreditCard::query()->distinct()->pluck('workspace_id'));
        $queued = 0;
        foreach ($withCards->chunk(500) as $ids) {
            foreach (Workspace::query()->whereKey($ids)->get(['id', 'timezone']) as $workspace) {
                if ($this->option('all') || Carbon::now($workspace->timezone)->hour === $hour) {
                    CloseCardStatements::dispatch($workspace->id);
                    $queued++;
                }
            }
        }
        $this->components->info("{$queued} workspace(s) queued.");

        return self::SUCCESS;
    }
}
