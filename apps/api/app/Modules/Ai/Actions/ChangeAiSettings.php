<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

/** A super-admin switches Claude off or on for everybody, or changes what it may cost in a month. It counts at once. */
final class ChangeAiSettings
{
    public function __construct(private readonly AdminAudit $audit, private readonly AiBudget $budget) {}

    /** @param  array{is_enabled?: bool, monthly_limit_micros?: int|null}  $data  only what is there changes */
    public function handle(User $admin, array $data): void
    {
        DB::transaction(function () use ($admin, $data): void {
            // The first change makes the row. Two admins at once take turns.
            AiSettings::query()->insertOrIgnore(['id' => 1]);
            $settings = AiSettings::query()->lockForUpdate()->sole();

            $changes = [];
            foreach ($data as $field => $new) {
                if ($settings->getAttribute($field) !== $new) {
                    $changes[$field] = ['old' => $settings->getAttribute($field), 'new' => $new];
                }
            }
            if ($changes === []) {
                return;
            }
            $settings->fill($data)->fill(['updated_by' => $admin->id]);

            $limit = $changes['monthly_limit_micros'] ?? null;
            if ($limit !== null && $limit['old'] !== null && ($limit['new'] === null || $limit['new'] > $limit['old'])) {
                // The emails can come again, for the new limit.
                $settings->fill(['warned_for' => null, 'stopped_for' => null]);
            }
            $settings->save();
            $this->audit->record($admin, 'ai.settings_changed', changes: $changes);
        });

        // A lower limit may be reached already.
        $this->budget->watch();
    }
}
