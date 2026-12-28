<?php

namespace App\Modules\Entitlements\Actions;

use App\Modules\Entitlements\Models\UserUiPrefs;
use App\Modules\Entitlements\Support\CapabilitiesCache;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Replaces how the acting member arranged the app in the bound workspace. */
final class SaveUiPrefs
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly CapabilitiesCache $cache,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{hidden_modules: list<string>, dashboard_layout: array{order: list<string>, hidden: list<string>}, nav_order: list<string>, quick_actions: list<string>}  $data
     */
    public function handle(string $userId, array $data): UserUiPrefs
    {
        $prefs = DB::transaction(function () use ($userId, $data): UserUiPrefs {
            $prefs = UserUiPrefs::of($userId);
            $prefs->fill($data);

            if (! $prefs->exists || $prefs->isDirty()) {
                $changed = array_keys($prefs->getDirty());
                $prefs->save();
                // The arrangement itself is nobody else's business; the log says only that it changed.
                $this->activity->record('ui_prefs.updated', $prefs, ['changed' => array_values(array_diff($changed, ['user_id']))]);
            }

            return $prefs;
        });

        $this->cache->forgetUser($this->context->requireId(), $userId);

        return $prefs;
    }
}
