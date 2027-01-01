<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\AuditSubject;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Modules\ModuleRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Stops a module for the people of every workspace, for when something in it breaks. Its jobs, its listeners and the records of
 * other modules that point at it go on, so nothing is lost and it comes back as it was. Pausing a paused one changes what
 * people read. The capabilities are cached under what the pauses say, so every member's next request knows.
 */
final class PauseModule
{
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly AdminAudit $audit,
    ) {}

    /** @param  array{ar: string|null, en: string|null}  $message  null is the standard sentence */
    public function handle(User $admin, string $moduleKey, array $message): void
    {
        $manifest = $this->modules->find($moduleKey) ?? throw ApiException::notFound();
        if ($manifest->alwaysOn()) {
            throw ApiException::unprocessable('module_is_core', __('admin::errors.module_cannot_pause'), ['module' => $moduleKey]);
        }

        DB::transaction(function () use ($admin, $moduleKey, $message): void {
            // Another admin can do the same, or turn it back on, at the same moment: both statements wait for that, and when the
            // row is gone after it, it is made again.
            do {
                $isNew = ModulePause::query()->insertOrIgnore([
                    'id' => (new ModulePause)->newUniqueId(), 'module_key' => $moduleKey, 'paused_by' => $admin->id, 'paused_at' => now(),
                ]) === 1;
                $pause = ModulePause::query()->where('module_key', $moduleKey)->lockForUpdate()->first();
            } while ($pause === null);

            $pause->fill(['message_ar' => $message['ar'], 'message_en' => $message['en']]);
            if ($isNew || $pause->isDirty()) {
                $pause->save();
                $this->audit->record($admin, 'module.paused', new AuditSubject(AdminAudit::MODULE, $moduleKey, $moduleKey), ['message' => array_filter($message)]);
            }
        });
        $this->entitlements->forget();
    }
}
