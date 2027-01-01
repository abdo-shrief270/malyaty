<?php

namespace App\Modules\Announcements\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\AuditSubject;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An admin writes an announcement or changes one, also one that shows already: then it changes for everybody who has not
 * closed it, and who closed it does not see it again.
 */
final class SaveAnnouncement
{
    private const array LOGGED = ['text_ar', 'text_en', 'audience', 'opens', 'starts_at', 'ends_at'];

    public function __construct(private readonly AdminAudit $audit) {}

    /**
     * @param  string|null  $id  null for a new one
     * @param  array<string, mixed>  $data  the fields of the model, `is_published` and `ends_now`; only what is sent changes
     * @return string the id
     *
     * @throws ValidationException
     */
    public function handle(User $admin, ?string $id, array $data): string
    {
        return DB::transaction(function () use ($admin, $id, $data): string {
            $announcement = $id === null ? new Announcement(['created_by' => $admin->id]) : Announcement::query()->lockForUpdate()->findOrFail($id);
            $wasPublished = $announcement->published_at !== null;
            $isPublished = $data['is_published'] ?? $wasPublished;
            $endsNow = $data['ends_now'] ?? false;
            unset($data['is_published'], $data['ends_now']);

            $announcement->fill($data);
            if ($isPublished !== $wasPublished) {
                $announcement->published_at = $isPublished ? now() : null;
            }
            $this->ensureComplete($announcement);
            if ($endsNow) {
                $this->end($announcement, $wasPublished && $isPublished);
            }
            if ($announcement->exists && ! $announcement->isDirty()) {
                return $announcement->id;
            }

            $changes = $this->changes($announcement);
            if ($isPublished !== $wasPublished) {
                $changes['is_published'] = ['old' => $wasPublished, 'new' => $isPublished];
            }
            $action = $announcement->exists ? 'announcement.updated' : 'announcement.created';
            $announcement->fill(['updated_by' => $admin->id])->save();
            $this->audit->record($admin, $action, new AuditSubject(AdminAudit::ANNOUNCEMENT, $announcement->id, $announcement->label()), $changes);

            return $announcement->id;
        });
    }

    /** At this moment, which for a planned one is before it starts. One that has ended keeps its end. */
    private function end(Announcement $announcement, bool $isPublished): void
    {
        if (! $isPublished) {
            throw ValidationException::withMessages(['ends_now' => __('announcements::errors.draft_cannot_end')]);
        }
        if ($announcement->state() !== 'ended') {
            $announcement->ends_at = now()->startOfSecond();
        }
    }

    /** What the fields must be together, whichever of them were sent. */
    private function ensureComplete(Announcement $announcement): void
    {
        $errors = [];
        if ($announcement->published_at !== null) {
            foreach (['text_ar', 'text_en'] as $text) {
                if ($announcement->getAttribute($text) === null) {
                    $errors[$text] = __('announcements::errors.text_needed');
                }
            }
        }
        // Only when one of the two is set: a planned one that was ended keeps the start it never reached.
        if ($announcement->isDirty(['starts_at', 'ends_at']) && $announcement->starts_at !== null && $announcement->ends_at !== null && ! $announcement->ends_at->isAfter($announcement->starts_at)) {
            $errors['ends_at'] = __('announcements::errors.ends_before_start');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<string, array{old: mixed, new: mixed}> */
    private function changes(Announcement $announcement): array
    {
        $plain = fn (mixed $value): mixed => $value instanceof DateTimeInterface ? $value->format('Y-m-d\TH:i:s\Z') : $value;
        $changes = [];
        foreach (self::LOGGED as $field) {
            if ($announcement->isDirty($field)) {
                $changes[$field] = ['old' => $plain($announcement->getOriginal($field)), 'new' => $plain($announcement->getAttribute($field))];
            }
        }

        return $changes;
    }
}
