<?php

namespace App\Modules\Announcements\Actions;

use App\Modules\Announcements\Models\AnnouncementPerson;
use App\Modules\Announcements\Support\AnnouncementsFor;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

/** A person saw an announcement, or closed it, which says that they saw it too. Doing either again changes nothing. */
final class NoteAnnouncement
{
    public function __construct(private readonly AnnouncementsFor $announcements) {}

    public function handle(User $user, string $id, bool $closed): void
    {
        DB::transaction(function () use ($user, $id, $closed): void {
            // Held, so that it is not deleted in between.
            $announcement = $this->announcements->showing($user)->sharedLock()->findOrFail($id);
            $person = ['announcement_id' => $announcement->id, 'user_id' => $user->id];

            AnnouncementPerson::query()->insertOrIgnore([...$person, 'id' => (new AnnouncementPerson)->newUniqueId(), 'seen_at' => now()]);
            if ($closed) {
                AnnouncementPerson::query()->where($person)->whereNull('closed_at')->update(['closed_at' => now()]);
            }
        });
    }
}
