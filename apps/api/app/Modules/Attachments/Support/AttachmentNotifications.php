<?php

namespace App\Modules\Attachments\Support;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Name;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Notifications\Support\Said;
use Illuminate\Support\Facades\Gate;

/** What is told about files: a warranty, a contract or another paper ends soon. To whoever sees its record. */
final class AttachmentNotifications
{
    public const string EXPIRING = 'attachment.expiring';

    /**
     * @return NotificationType<Attachment>
     */
    public static function expiring(): NotificationType
    {
        return new NotificationType(
            key: self::EXPIRING,
            group: 'attachments',
            texts: 'attachments::notifications',
            subject: 'attachment',
            permission: 'attachments.view',
            load: fn (array $ids, User $user) => Attachment::query()->whereKey($ids)->get()->filter(fn (Attachment $attachment): bool => Gate::forUser($user)->allows('view', $attachment)),
            say: self::say(...),
            isFor: fn (Attachment $attachment, string $on, string $today): bool => $attachment->expires_on === $on && $on >= $today,
            days: (int) config('attachments.reminder_days'),
            order: 40,
        );
    }

    private static function say(Attachment $attachment, string $on, string $day): Said
    {
        $title = __("attachments::notifications.ends.{$attachment->kind}", ['when' => Days::say($on, $day)]);

        return new Said($title, $attachment->original_name, 'paperclip', __('attachments::notifications.file', ['name' => Name::in($attachment->original_name), 'date' => Days::date($on, $day)]),
            target: ['kind' => $attachment->attachable_type, 'id' => $attachment->attachable_id]);
    }
}
