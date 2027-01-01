<?php

namespace App\Modules\Announcements\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\AuditSubject;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

/** Removes an announcement for good, with who saw it. */
final class DeleteAnnouncement
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function handle(User $admin, string $id): void
    {
        DB::transaction(function () use ($admin, $id): void {
            $announcement = Announcement::query()->lockForUpdate()->findOrFail($id);
            $announcement->delete();
            $this->audit->record($admin, 'announcement.deleted', new AuditSubject(AdminAudit::ANNOUNCEMENT, $announcement->id, $announcement->label()));
        });
    }
}
