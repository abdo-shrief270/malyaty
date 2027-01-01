<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Models\UserNote;
use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

/** Writes what support should know about a user, or removes it with null. The audit log says who changed it, not what it says. */
final class ChangeUserNote
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function handle(User $admin, User $user, ?string $note): void
    {
        DB::transaction(function () use ($admin, $user, $note): void {
            // Two admins at once take turns. A user who is removed for good meanwhile leaves no note behind.
            User::withTrashed()->whereNull('purged_at')->lockForUpdate()->findOrFail($user->id);

            $row = UserNote::query()->where('user_id', $user->id)->first();
            if ($row?->note === $note) {
                return;
            }
            $note === null
                ? $row?->delete()
                : ($row ?? new UserNote(['user_id' => $user->id]))->fill(['note' => $note, 'updated_by' => $admin->id])->save();
            $this->audit->record($admin, 'user.note_changed', $user, ['removed' => $note === null]);
        });
    }
}
