<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Events\AssetReminderDue;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Entitlements\ModuleGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Raises AssetReminderDue for what has become due in the bound workspace, from a job where nobody acts. `announced_at` keeps
 * that it was said: once, also when the job runs twice or twice at once. Those of archived cost centers rest, and so do all
 * while the module is off.
 */
final class AnnounceDueReminders
{
    public function __construct(private readonly LogBook $book, private readonly ModuleGate $modules, private readonly ActivityLogger $activity) {}

    public function handle(): void
    {
        if (! $this->modules->enabled('cost_centers')) {
            return;
        }
        foreach ($this->waiting()->orderBy('asset_reminders.id')->pluck('asset_reminders.id') as $id) {
            try {
                DB::transaction(fn () => $this->announce($id));
            } catch (Throwable $e) {
                // It is tried again the next day, and stops nothing else.
                report($e);
            }
        }
    }

    private function announce(string $id): void
    {
        AssetReminder::query()->whereKey($id)->lock('for no key update')->first(['id']);
        // Once more, now that nobody else can say that it is done or announce it.
        $reminder = $this->waiting()->find($id);
        if ($reminder !== null) {
            AssetReminder::query()->whereKey($id)->update(['announced_at' => now()]);
            $this->activity->record('asset_reminder.due', $reminder, $reminder->only(['cost_center_id', 'title', 'due_on', 'due_odometer']));
            event(new AssetReminderDue($reminder->workspace_id, $reminder->id));
        }
    }

    /**
     * @return Builder<AssetReminder>
     */
    private function waiting(): Builder
    {
        $today = $this->book->today();

        return AssetReminder::query()->withOdometer()->reached($today)->awake($today)->whereNull('announced_at')
            ->whereIn('cost_center_id', CostCenter::query()->select('id')->where('is_archived', false));
    }
}
