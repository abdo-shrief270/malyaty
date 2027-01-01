<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Kernel\Activity\ImpersonationContext;
use App\Modules\Notifications\Models\Notification;
use Illuminate\Database\Eloquent\Builder;

/**
 * Marks notifications of one member of the bound workspace as read. Support that acts as the member reads for itself, and marks
 * nothing. It is no entry in the activity log: nothing of the workspace changes.
 */
final class ReadNotifications
{
    public function __construct(private readonly ImpersonationContext $impersonation) {}

    public function one(Notification $notification): void
    {
        if ($notification->read_at === null && $this->impersonation->impersonationId() === null) {
            $notification->update(['read_at' => now()]);
        }
    }

    /**
     * @param  string|null  $upTo  the id of the newest one they saw; null for all
     * @return int how many are left
     */
    public function all(string $userId, ?string $upTo): int
    {
        $unread = Notification::query()->unread()->where('user_id', $userId);
        if ($this->impersonation->impersonationId() === null) {
            $unread->clone()->when($upTo !== null, fn (Builder $query) => $query->where('id', '<=', $upTo))->update(['read_at' => now()]);
        }

        return $unread->count();
    }
}
