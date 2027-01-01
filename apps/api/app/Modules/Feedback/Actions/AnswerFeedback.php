<?php

namespace App\Modules\Feedback\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\AuditSubject;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Notifications\FeedbackAnswered;
use App\Modules\Kernel\Support\WebLink;
use Illuminate\Support\Facades\DB;

/**
 * An admin answers a message. The person reads it in the app and gets it by email, if they confirmed the address: it may
 * not be theirs otherwise. Another answer takes the place of the last one and is mailed too.
 */
final class AnswerFeedback
{
    public function __construct(private readonly AdminAudit $audit) {}

    /** @return bool false when nobody was written to: the person is suspended, gone or never confirmed the address. The answer is kept */
    public function handle(User $admin, string $id, string $answer): bool
    {
        return DB::transaction(function () use ($admin, $id, $answer): bool {
            $item = FeedbackItem::query()->lockForUpdate()->findOrFail($id);
            $item->fill(['answer' => $answer, 'answered_at' => now()])->save();

            $person = $item->user;
            $isEmailed = $person !== null && ! $person->trashed() && $person->hasVerifiedEmail();
            if ($isEmailed) {
                $mail = new FeedbackAnswered(WebLink::to('/app/settings/feedback', $person->locale), $item->id, $item->title, $answer);
                DB::afterCommit(fn () => $person->notify($mail));
            }
            $this->audit->record($admin, 'feedback.answered', new AuditSubject(AdminAudit::FEEDBACK, $item->id, $item->title), ['emailed' => $isEmailed]);

            return $isEmailed;
        });
    }
}
