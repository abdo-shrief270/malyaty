<?php

namespace App\Modules\CostCenters\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `asset_reminder.due`: the day or the odometer of a reminder is reached. Once, and once more after it was put off, moved or done
 * and due again. After the commit, with ids only. Every member with `cost_centers.view` may be told.
 */
final readonly class AssetReminderDue implements ShouldDispatchAfterCommit
{
    public function __construct(public string $workspaceId, public string $reminderId) {}
}
