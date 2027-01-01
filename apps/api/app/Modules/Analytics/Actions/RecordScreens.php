<?php

namespace App\Modules\Analytics\Actions;

use App\Modules\Admin\Support\Platform;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Tenancy\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Writes which screens somebody opened. A client may still show, or send late, a module that the workspace has not on: that
 * is no use of it, and no mistake to tell the client about.
 */
final class RecordScreens
{
    public function __construct(private readonly RecordUse $record, private readonly Platform $platform, private readonly ModuleGate $gate) {}

    /**
     * @param  list<array{name: string, workspace_id: string|null, module: string, day: CarbonImmutable}>  $uses  in workspaces of theirs
     */
    public function handle(string $userId, array $uses): void
    {
        $workspaces = Workspace::query()->findMany(array_filter(array_column($uses, 'workspace_id')))->keyBy('id');

        $this->record->handle($userId, array_values(array_filter($uses, function (array $use) use ($workspaces): bool {
            if ($use['workspace_id'] === null) {
                return true;
            }
            $workspace = $workspaces->get($use['workspace_id']);

            return $workspace !== null && $this->platform->within($workspace, null, fn (): bool => $this->gate->enabled($use['module']));
        })));
    }
}
