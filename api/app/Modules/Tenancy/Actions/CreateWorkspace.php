<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Events\WorkspaceCreated;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Support\Facades\DB;

/** A new workspace with its creator as the owner. */
final class CreateWorkspace
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly PermissionResolver $permissions,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{type: string, persona?: string|null, name: string, base_currency?: string|null, country?: string|null, timezone?: string|null, locale?: string|null}  $data
     */
    public function handle(User $owner, array $data): Workspace
    {
        return DB::transaction(function () use ($owner, $data): Workspace {
            $workspace = Workspace::query()->create([
                'type' => $data['type'],
                'persona' => $data['persona'] ?? Workspace::PERSONAS[$data['type']][0],
                'name' => $data['name'],
                'owner_id' => $owner->id,
                'base_currency' => $data['base_currency'] ?? $owner->display_currency,
                'country' => $data['country'] ?? config('product.defaults.country'),
                'timezone' => $data['timezone'] ?? $owner->timezone,
                'locale' => $data['locale'] ?? $owner->locale,
            ]);

            $this->context->runAs($workspace, function () use ($workspace, $owner): void {
                $role = Role::system(Role::OWNER);
                WorkspaceMember::query()->create([
                    'user_id' => $owner->id,
                    'role_id' => $role->id,
                    'status' => WorkspaceMember::ACTIVE,
                    'joined_at' => now(),
                ]);
                $this->context->actingAs($owner->id, $role->key, $this->permissions->for($role));

                $this->activity->record('workspace.created', $workspace);
                event(new WorkspaceCreated($workspace));
            });

            if ($owner->last_workspace_id === null) {
                $owner->forceFill(['last_workspace_id' => $workspace->id])->saveQuietly();
            }

            return $workspace;
        });
    }
}
