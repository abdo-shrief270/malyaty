<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Changes the workspace's own settings. The base currency is fixed at creation: every stored `base_amount` is in it.
 * Another persona changes what the home page shows first; categories and modules stay as they are.
 */
final class UpdateWorkspace
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * @param  array{persona?: string, name?: string, country?: string, timezone?: string, locale?: string}  $data
     */
    public function handle(Workspace $workspace, array $data): Workspace
    {
        return DB::transaction(function () use ($workspace, $data): Workspace {
            $workspace->fill(collect($data)->only(['persona', 'name', 'country', 'timezone', 'locale'])->all());

            if ($workspace->isDirty()) {
                $this->activity->record('workspace.updated', $workspace, ActivityLogger::changes($workspace));
                $workspace->save();
            }

            return $workspace;
        });
    }
}
