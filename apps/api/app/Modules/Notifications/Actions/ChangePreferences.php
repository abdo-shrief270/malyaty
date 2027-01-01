<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Notifications\Models\NotificationPreference;
use Illuminate\Support\Facades\DB;

/** Changes what one member of the bound workspace is told about, and how. What is not named stays as it is. */
final class ChangePreferences
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * @param  array<string, array{push?: bool, email?: bool}>  $channels  by the key of a group or a digest
     */
    public function handle(string $userId, array $channels, ?int $daysBefore = null): void
    {
        DB::transaction(function () use ($userId, $channels, $daysBefore): void {
            // Always in one order, so that two requests at once wait for each other and never both.
            ksort($channels);
            $changed = null;
            foreach ($channels as $key => $chosen) {
                $row = NotificationPreference::row($userId, $key)->lockForUpdate()->firstOrFail();
                // `+` keeps the left side.
                $after = $chosen + $row->channels;
                if ($after != $row->channels) {
                    $row->update(['channels' => $after]);
                    $changed = $row;
                }
            }
            if ($daysBefore !== null) {
                $row = NotificationPreference::row($userId, NotificationPreference::DAYS_BEFORE)->lockForUpdate()->firstOrFail();
                if ($row->days_before !== $daysBefore) {
                    $row->update(['days_before' => $daysBefore]);
                    $changed = $row;
                }
            }

            if ($changed !== null) {
                // What somebody wants to hear about is nobody else's business, so the log says only that they changed it.
                $this->activity->record('notification_preferences.updated', $changed, userId: $userId);
            }
        });
    }
}
