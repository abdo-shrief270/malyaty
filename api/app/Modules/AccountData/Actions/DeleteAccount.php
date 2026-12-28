<?php

namespace App\Modules\AccountData\Actions;

use App\Modules\AccountData\Notifications\AccountDeleted;
use App\Modules\AccountData\Support\UserWorkspaces;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Actions\SignOutEverywhere;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Support\WebLink;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Actions\DeleteWorkspace;
use App\Modules\Tenancy\Actions\RemoveMember;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the user's own account. Nobody can sign in to it from this moment, the workspaces they own are closed, and they
 * leave the workspaces of others. Until the date in the email, support can take it back (Admin\Actions\RestoreUser); then
 * `account:purge` removes everything for good.
 *
 * A workspace that other people work in is not theirs alone to take away: it is handed over or closed first.
 */
final class DeleteAccount
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly UserWorkspaces $workspaces,
        private readonly DeleteWorkspace $closeWorkspace,
        private readonly RemoveMember $leave,
        private readonly SignOutEverywhere $signOut,
    ) {}

    /**
     * @throws ApiException `409 workspaces_have_members`, `422 super_admin_cannot_delete`
     */
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $isThere = User::query()->whereKey($user->id)->lockForUpdate()->exists();
            if (! $isThere) {
                throw ApiException::notFound();
            }
            // The flag is taken away on the console first, where it is on record who decided.
            if (SuperAdmins::is($user)) {
                throw ApiException::unprocessable('super_admin_cannot_delete', __('account_data::errors.super_admin_cannot_delete'));
            }

            // Against closing one of them or handing it over at the same moment.
            Workspace::query()->where('owner_id', $user->id)->orderBy('id')->lockForUpdate()->pluck('id');
            $owned = $this->workspaces->owned($user);
            $shared = $owned->filter(fn (WorkspaceMember $member) => (int) $member->getAttribute('other_members') > 0);
            if ($shared->isNotEmpty()) {
                throw ApiException::conflict('workspaces_have_members', __('account_data::errors.workspaces_have_members'), [
                    'workspaces' => $shared->map(fn (WorkspaceMember $member): array => ['id' => $member->workspace_id, 'name' => $member->workspace->name])->values()->all(),
                ]);
            }

            $purgeAfter = now()->addDays((int) config('product.deletion_days'))->startOfSecond();

            foreach ($owned as $member) {
                $this->asMember($member, fn () => $this->closeWorkspace->handle($member->workspace, $purgeAfter));
            }
            // One that support closed waits for no one any more.
            Workspace::onlyTrashed()->where('owner_id', $user->id)->whereNull('purge_after')->update(['purge_after' => $purgeAfter]);

            foreach ($this->workspaces->joined($user) as $member) {
                $this->asMember($member, fn () => $this->leave->handle($member));
            }

            $this->signOut->handle($user);
            $user->forceFill(['purge_after' => $purgeAfter, 'last_workspace_id' => null])->saveQuietly();
            $user->delete();

            DB::afterCommit(fn () => $user->notify(new AccountDeleted(WebLink::to('/support', $user->locale), $purgeAfter->toDateString())));
        });
    }

    /** The workspace's activity log names them, as if they had closed or left it by themselves. */
    private function asMember(WorkspaceMember $member, Closure $callback): void
    {
        $this->context->runAs($member->workspace, function () use ($member, $callback): void {
            $this->context->actingAs((string) $member->user_id, $member->role->key, []);
            $callback();
        });
    }
}
