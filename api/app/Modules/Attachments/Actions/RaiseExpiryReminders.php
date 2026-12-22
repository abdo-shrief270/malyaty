<?php

namespace App\Modules\Attachments\Actions;

use App\Modules\Attachments\Events\AttachmentExpiring;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Raises AttachmentExpiring for the files of the bound workspace that end within the next days. `reminded_for` keeps
 * the date a file was reminded of, so it is raised once, and once more only if the date changes. Files that have
 * already ended are left alone, and so are those on a record that is gone or whose module is off.
 *
 * The mark and what the listeners store belong together: when a listener fails, that file stays unmarked and is tried
 * again the next morning, and the other files go on.
 */
final class RaiseExpiryReminders
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly AttachableTypes $types,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @return int how many reminders were raised
     */
    public function handle(): int
    {
        $today = Carbon::now($this->context->requireWorkspace()->workspaceTimezone());
        $raised = 0;

        $this->waiting()
            ->whereIn('attachable_type', $this->types->enabledAliases())
            ->whereBetween('expires_on', [$today->toDateString(), $today->copy()->addDays((int) config('attachments.reminder_days'))->toDateString()])
            ->with('attachable')
            ->lazyById(200)
            ->each(function (Attachment $attachment) use (&$raised): void {
                if ($attachment->attachable === null) {
                    return;
                }
                try {
                    $raised += (int) $this->raise($attachment);
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $raised;
    }

    private function raise(Attachment $attachment): bool
    {
        return DB::transaction(function () use ($attachment): bool {
            // Taken in one statement: two jobs at once, or a job that runs again, raise it once.
            $taken = $this->waiting()->whereKey($attachment->id)->where('expires_on', $attachment->expires_on)
                ->update(['reminded_for' => $attachment->expires_on]);
            if ($taken !== 1) {
                return false;
            }

            $this->activity->record('attachment.expiry_reminded', $attachment, $attachment->only(['attachable_type', 'attachable_id', 'original_name', 'expires_on']));
            event(new AttachmentExpiring(
                $attachment->workspace_id,
                $attachment->id,
                $attachment->attachable_type,
                $attachment->attachable_id,
                $attachment->kind,
                (string) $attachment->expires_on,
                $attachment->uploaded_by,
            ));

            return true;
        });
    }

    /**
     * @return Builder<Attachment>
     */
    private function waiting(): Builder
    {
        return Attachment::query()->whereNotNull('expires_on')->whereRaw('reminded_for is distinct from expires_on');
    }
}
