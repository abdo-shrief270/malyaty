<?php

namespace App\Modules\Categories\Console;

use App\Modules\Categories\Actions\SeedDefaultCategories;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;

/** For the workspaces that were created before this module existed. */
final class SeedDefaultCategoriesCommand extends Command
{
    protected $signature = 'categories:seed-defaults';

    protected $description = 'Give the default categories to the workspaces that never had them, and add missing system categories';

    protected $help = 'Safe to run again. A workspace gets the default categories once: one whose members deleted all of them does not get them back, and one that made its own categories first keeps exactly those. Missing system categories are added to every workspace.';

    public function handle(SeedDefaultCategories $seed, WorkspaceContext $context): int
    {
        $added = 0;
        foreach (Workspace::query()->lazyById() as $workspace) {
            $added += $context->runAs($workspace, fn (): int => $seed->handle());
        }
        $this->components->info($added.' categories added.');

        return self::SUCCESS;
    }
}
