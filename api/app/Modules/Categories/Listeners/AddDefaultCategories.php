<?php

namespace App\Modules\Categories\Listeners;

use App\Modules\Categories\Actions\SeedDefaultCategories;
use App\Modules\Tenancy\Events\WorkspaceCreated;

/**
 * A new workspace has its categories from its first moment. Runs inside the transaction that creates the workspace,
 * so a workspace without them cannot exist.
 */
final class AddDefaultCategories
{
    public function __construct(private readonly SeedDefaultCategories $seed) {}

    public function handle(WorkspaceCreated $event): void
    {
        $this->seed->handle();
    }
}
