<?php

namespace App\Modules\Feedback\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\AuditSubject;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** An admin sorts a message: its status, whether everybody sees the idea, and a note for the other admins. */
final class UpdateFeedback
{
    public function __construct(private readonly AdminAudit $audit) {}

    /**
     * @param  array{status?: string, is_public?: bool, admin_note?: string|null}  $data  only what is sent changes
     *
     * @throws ValidationException
     */
    public function handle(User $admin, string $id, array $data): void
    {
        DB::transaction(function () use ($admin, $id, $data): void {
            $item = FeedbackItem::query()->lockForUpdate()->findOrFail($id);
            if (($data['is_public'] ?? false) && $item->kind !== FeedbackItem::IDEA) {
                throw ValidationException::withMessages(['is_public' => __('feedback::errors.only_ideas_public')]);
            }

            $before = $item->only(['status', 'is_public']);
            $item->fill($data);
            if (! $item->isDirty()) {
                return;
            }

            $changes = [];
            foreach ($before as $attribute => $old) {
                if ($item->isDirty($attribute)) {
                    $changes[$attribute] = ['old' => $old, 'new' => $item->getAttribute($attribute)];
                }
            }
            if ($item->isDirty('admin_note')) {
                // That it changed, not what it says.
                $changes['admin_note'] = 'changed';
            }
            $item->save();
            $this->audit->record($admin, 'feedback.updated', new AuditSubject(AdminAudit::FEEDBACK, $item->id, $item->title), $changes);
        });
    }
}
