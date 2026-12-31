<?php

namespace App\Modules\Projects\Actions;

use App\Modules\Entitlements\Actions\AutoEnableModules;
use App\Modules\Projects\Models\Project;

/**
 * Tells the modules how a project is billed (`auto_enable_on` with `project.saved:billing_type=hourly`). After the transaction
 * that stored the project and never inside it: see AutoEnableModules.
 */
final class SwitchOnTimeTracking
{
    public function __construct(private readonly AutoEnableModules $autoEnable) {}

    /**
     * @return list<string> the keys that were switched on now, for the notice with its undo
     */
    public function handle(Project $project): array
    {
        // The project is stored. An error now would make the client create it again, so it is only reported.
        return rescue(fn (): array => $this->autoEnable->handle('project.saved', ['billing_type' => $project->billing_type]), []);
    }
}
