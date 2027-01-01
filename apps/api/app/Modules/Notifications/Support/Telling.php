<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Models\Notification;

/**
 * Makes the text of notifications for the acting member, in the language of the moment. Every time from the subject itself, and
 * with the rights of now: what somebody lost sight of since says nothing.
 */
final class Telling
{
    public function __construct(private readonly NotificationTypes $types) {}

    /**
     * For the list: each as it read on the day it came. Fills `said`.
     *
     * @param  iterable<Notification>  $notifications
     */
    public function read(iterable $notifications, User $user): void
    {
        $byType = [];
        foreach ($notifications as $notification) {
            $byType[$notification->type][] = $notification;
        }
        foreach ($byType as $key => $ofType) {
            $type = $this->types->find($key);
            if ($type === null || ! $this->types->isShown($type)) {
                continue;
            }
            $subjects = $type->load(array_values(array_unique(array_column($ofType, 'subject_id'))), $user);
            foreach ($ofType as $notification) {
                $subject = $subjects[$notification->subject_id] ?? null;
                $notification->said = $subject === null ? null : $type->say($subject, $notification->data['on'], Days::of($notification->created_at));
            }
        }
    }

    /** For sending: what it says today, or null when the member is not to be told any more. */
    public function stillFor(Notification $notification, User $user): ?Said
    {
        $type = $this->types->find($notification->type);
        if ($type === null || ! $this->types->isShown($type)) {
            return null;
        }
        $subject = $type->load([$notification->subject_id], $user)[$notification->subject_id] ?? null;
        [$on, $today] = [$notification->data['on'], Days::today()];

        return $subject !== null && $type->isFor($subject, $on, $today, $user) ? $type->say($subject, $on, $today) : null;
    }
}
