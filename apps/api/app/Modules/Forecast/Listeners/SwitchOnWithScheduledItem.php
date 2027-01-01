<?php

namespace App\Modules\Forecast\Listeners;

use App\Modules\Entitlements\Actions\AutoEnableModules;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use Illuminate\Support\Facades\DB;

/**
 * A scheduled item was made: the modules with `scheduled_item.created` in `auto_enable_on` are switched on, unless somebody has switched them off before. After
 * the outermost transaction and never inside it: see AutoEnableModules. So a change that the assistant only tries switches nothing on.
 */
final class SwitchOnWithScheduledItem
{
    public function __construct(private readonly WorkspaceContext $context, private readonly AutoEnableModules $autoEnable) {}

    public function handle(ScheduledItem $item): void
    {
        // Everybody sees which modules are on, and the log who caused it.
        if ($item->isPrivate()) {
            return;
        }
        DB::afterCommit(function () use ($item): void {
            if ($this->context->id() === $item->workspace_id) {
                // The item is stored. An error now would make the client create it again, so it is only reported.
                rescue(fn () => $this->autoEnable->handle('scheduled_item.created'));
            }
        });
    }
}
