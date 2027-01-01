<?php

namespace App\Modules\Feedback\Actions;

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Support\Facades\DB;

/** A person takes back what they sent, with the votes it got. The panel's log keeps what was done, without their words. */
final class DeleteFeedback
{
    public function handle(User $user, string $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            FeedbackItem::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id)->delete();
            AdminAuditLog::query()->where('subject_type', AdminAudit::FEEDBACK)->where('subject_id', $id)->update(['subject_label' => null]);
        });
    }
}
