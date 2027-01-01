<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Admin\Models\UserNote;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * A user as the panel sees them. Every field is named here: the password, the remember token, the two-factor secret
 * and the recovery codes are never among them.
 *
 * @mixin User
 */
final class AdminUserResource extends JsonResource
{
    /** @var Collection<int, WorkspaceMember>|null */
    private ?Collection $memberships = null;

    /** @var Collection<int, UserDevice>|null */
    private ?Collection $devices = null;

    private ?UserNote $note = null;

    /**
     * The long form, for one user: with their workspaces, the devices that are signed in and what support noted.
     *
     * @param  Collection<int, WorkspaceMember>  $memberships
     * @param  Collection<int, UserDevice>  $devices
     */
    public function withDetails(Collection $memberships, Collection $devices, ?UserNote $note): self
    {
        $this->note = $note;
        $this->memberships = $memberships;
        $this->devices = $devices;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $suspendedAt = $this->resource->getAttribute('deleted_at');
        $superAdmin = SuperAdmins::is($this->resource);
        $suspended = $this->resource->trashed();

        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'locale' => $this->locale,
            'display_currency' => $this->display_currency,
            'timezone' => $this->timezone,
            'email_verified' => $this->hasVerifiedEmail(),
            'email_verified_at' => $this->email_verified_at?->toIso8601ZuluString(),
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            'super_admin' => $superAdmin,
            'suspended' => $suspended,
            'suspended_at' => $suspendedAt instanceof Carbon ? $suspendedAt->toIso8601ZuluString() : null,
            'purge_after' => $this->purge_after?->toIso8601ZuluString(),
            'last_workspace_id' => $this->last_workspace_id,
            'created_at' => $this->created_at->toIso8601ZuluString(),
            // The rules are the Actions'; this only saves the panel from offering what would be refused.
            'can' => [
                'suspend' => ! $superAdmin && ! $suspended,
                'restore' => $suspended,
                'impersonate' => ! $superAdmin && ! $suspended,
            ],
        ];

        if ($this->memberships !== null && $this->devices !== null) {
            $data['workspaces'] = $this->memberships->map(fn (WorkspaceMember $member): array => [
                'id' => $member->workspace_id,
                'name' => $member->workspace->name,
                'type' => $member->workspace->type,
                'role' => RoleRef::of($member->role),
                'status' => $member->status,
                'is_owner' => $member->workspace->owner_id === $this->id,
                'closed' => $member->workspace->trashed(),
                'joined_at' => $member->joined_at?->toIso8601ZuluString(),
            ])->values()->all();
            $data['devices'] = $this->devices->map(fn (UserDevice $device): array => [
                'id' => $device->id,
                'platform' => $device->platform,
                'name' => $device->name,
                'last_seen_at' => $device->last_seen_at->toIso8601ZuluString(),
                'created_at' => $device->created_at->toIso8601ZuluString(),
            ])->values()->all();
            $data['support_note'] = $this->note === null ? null : [
                'note' => $this->note->note,
                'updated_by' => $this->note->updatedBy === null ? null : UserRef::of($this->note->updatedBy),
                'updated_at' => $this->note->updated_at->toIso8601ZuluString(),
            ];
        }

        return $data;
    }
}
