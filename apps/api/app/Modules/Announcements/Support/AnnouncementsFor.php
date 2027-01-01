<?php

namespace App\Modules\Announcements\Support;

use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;

/** What shows to one person now. */
final class AnnouncementsFor
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /** The one that began to show last, of those they have not closed. */
    public function current(User $user): ?Announcement
    {
        return $this->showing($user)
            ->whereDoesntHave('people', fn (Builder $people) => $people->where('user_id', $user->id)->whereNotNull('closed_at'))
            ->orderByRaw('greatest(published_at, starts_at) desc')->orderByDesc('id')
            ->first();
    }

    /**
     * Closed ones too.
     *
     * @return Builder<Announcement>
     */
    public function showing(User $user): Builder
    {
        // The owner of a workspace is a member of it.
        $personas = $this->context->withoutTenancy(fn (): array => Workspace::query()
            ->whereIn('id', WorkspaceMember::query()->select('workspace_id')->where('user_id', $user->id)->where('status', WorkspaceMember::ACTIVE))
            ->distinct()->pluck('persona')->all());

        return Announcement::query()->showing()->whereIn('audience', ['all', ...array_keys(array_intersect(Announcement::AUDIENCES, $personas))]);
    }
}
