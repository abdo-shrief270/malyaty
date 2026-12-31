<?php

namespace App\Modules\Assistant\Console;

use App\Modules\Assistant\Actions\PrunePhotos;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;

/** Scheduled every night. */
final class PrunePhotosCommand extends Command
{
    protected $signature = 'assistant:prune-photos';

    protected $description = 'Delete the photos in chats with Claude that are older than thirty days';

    public function handle(WorkspaceContext $context, PrunePhotos $prune): int
    {
        // Closed workspaces too: thirty days are thirty days.
        $deleted = Workspace::withTrashed()->select('id')->lazyById(500)
            ->sum(fn (Workspace $workspace): int => $context->runAs($workspace->id, fn () => $prune->handle()));

        $this->components->info("{$deleted} photo(s) deleted.");

        return self::SUCCESS;
    }
}
