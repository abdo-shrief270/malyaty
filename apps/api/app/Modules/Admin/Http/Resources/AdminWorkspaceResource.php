<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Admin\Support\PlanDirectory;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * A workspace as the panel sees it. In the list it comes from Support\WorkspaceList, which adds `plan_id`,
 * `members_count` and `near_limits`; for one workspace it comes with Support\WorkspaceOverview.
 *
 * @mixin Workspace
 */
final class AdminWorkspaceResource extends JsonResource
{
    /**
     * @var array{plan: Plan, usage: list<array<string, mixed>>, members: Collection<int, WorkspaceMember>, modules: list<array<string, mixed>>}|null
     */
    private ?array $overview = null;

    /**
     * The long form, for one workspace: with its members, usage and modules.
     *
     * @param  array{plan: Plan, usage: list<array<string, mixed>>, members: Collection<int, WorkspaceMember>, modules: list<array<string, mixed>>}  $overview
     */
    public function withOverview(array $overview): self
    {
        $this->overview = $overview;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $closedAt = $this->resource->getAttribute('deleted_at');
        $planId = $this->resource->getAttribute('plan_id');
        $plan = $this->overview['plan'] ?? app(PlanDirectory::class)->find(is_string($planId) ? $planId : null);

        $data = [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            // The owner may be suspended; they still own the workspace.
            'owner' => UserRef::of($this->owner ?? $this->resource->owner()->withTrashed()->firstOrFail()),
            'base_currency' => $this->base_currency,
            'country' => $this->country,
            'timezone' => $this->timezone,
            'locale' => $this->locale,
            'budget_mode' => $this->budget_mode,
            'plan' => $plan === null ? null : PlanRef::of($plan),
            'members_count' => $this->overview === null
                ? (int) $this->resource->getAttribute('members_count')
                : $this->overview['members']->filter(fn (WorkspaceMember $member) => $member->isActive())->count(),
            'closed' => $this->resource->trashed(),
            'closed_at' => $closedAt instanceof Carbon ? $closedAt->toIso8601ZuluString() : null,
            'purge_after' => $this->purge_after?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];

        if ($this->overview === null) {
            $nearLimits = $this->resource->getAttribute('near_limits');
            $data['near_limits'] = is_string($nearLimits) ? json_decode($nearLimits, true) : null;
        } else {
            $data['members'] = $this->overview['members']->map(fn (WorkspaceMember $member): array => [
                'id' => $member->id,
                'user' => $member->user === null ? null : UserRef::of($member->user),
                'invited_email' => $member->invited_email,
                'role' => RoleRef::of($member->role),
                'status' => $member->status,
                'joined_at' => $member->joined_at?->toIso8601ZuluString(),
            ])->values()->all();
            $data['usage'] = $this->overview['usage'];
            $data['modules'] = $this->overview['modules'];
        }

        return $data;
    }
}
