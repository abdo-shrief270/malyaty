<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Members;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Notifications\Support\Preferences;
use Illuminate\Support\Str;

/**
 * Tells every member of the bound workspace whom it concerns, once each: again for the same subject and day it adds nothing,
 * also when two run at once. The rows are there at once; push goes out after the commit, in the day hours of the workspace.
 *
 * Call it from a job (Jobs\TellMembers), so that a failure never costs somebody the thing it is about.
 */
final class Notify
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly NotificationTypes $types,
        private readonly Members $members,
    ) {}

    /**
     * @param  string  $type  the key of a registered type
     * @param  string  $on  the day it is about, Y-m-d
     * @param  string|null  $except  a user who needs no telling, such as the one who did it
     */
    public function handle(string $type, string $subjectId, string $on, ?string $except = null): void
    {
        $type = $this->types->get($type);
        $this->members->each(function (User $user) use ($type, $subjectId, $on, $except): void {
            if ($user->id !== $except) {
                $this->tell($user, $type, [$subjectId => $on], Preferences::of($user->id));
            }
        });
    }

    /**
     * Tells the acting member about those of the subjects that concern them.
     *
     * @param  NotificationType<*>  $type
     * @param  array<string, string>  $days  id => the day it is about
     */
    public function tell(User $user, NotificationType $type, array $days, Preferences $preferences): void
    {
        if ($days === [] || ! $this->types->isShown($type)) {
            return;
        }
        $today = Days::today();
        foreach ($type->load(array_map(strval(...), array_keys($days)), $user) as $id => $subject) {
            if ($type->isFor($subject, $days[$id], $today, $user)) {
                $this->write($user, $type, $id, $days[$id], $preferences->push($type));
            }
        }
    }

    /**
     * @param  NotificationType<*>  $type
     */
    private function write(User $user, NotificationType $type, string $subjectId, string $on, bool $push): void
    {
        $id = Str::lower((string) Str::ulid());
        $deliverAt = $push ? Days::nextMoment()->utc() : null;
        $isNew = Notification::query()->insertOrIgnore([
            'id' => $id,
            'workspace_id' => $this->context->requireId(),
            'user_id' => $user->id,
            'type' => $type->key,
            'subject_type' => $type->subject,
            'subject_id' => $subjectId,
            'data' => json_encode(['on' => $on], JSON_THROW_ON_ERROR),
            'dedupe_key' => "{$type->key}:{$subjectId}:{$on}",
            'deliver_at' => $deliverAt,
            'created_at' => now(),
        ]) === 1;

        if ($isNew && $deliverAt !== null) {
            DeliverNotification::dispatch($id)->delay($deliverAt)->afterCommit();
        }
    }
}
