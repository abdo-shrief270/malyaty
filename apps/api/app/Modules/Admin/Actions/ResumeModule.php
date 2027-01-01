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

/** Opens a paused module again, for everybody who had it. */
final class ResumeModule
{
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly AdminAudit $audit,
    ) {}

    public function handle(User $admin, string $moduleKey): void
    {
        if ($this->modules->find($moduleKey) === null) {
            throw ApiException::notFound();
        }

        DB::transaction(function () use ($admin, $moduleKey): void {
            // Of two at once the second waits here and finds nothing.
            $pause = ModulePause::query()->where('module_key', $moduleKey)->lockForUpdate()->first() ?? throw ApiException::notFound();
            $pause->delete();
            $this->audit->record($admin, 'module.resumed', new AuditSubject(AdminAudit::MODULE, $moduleKey, $moduleKey), ['paused_at' => $pause->paused_at->toIso8601ZuluString()]);
        });
        $this->entitlements->forget();
    }
}
