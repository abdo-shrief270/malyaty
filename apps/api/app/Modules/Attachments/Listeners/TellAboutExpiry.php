<?php

namespace App\Modules\Attachments\Listeners;

use App\Modules\Attachments\Events\AttachmentExpiring;
use App\Modules\Attachments\Support\AttachmentNotifications;
use App\Modules\Notifications\Actions\Notify;

/**
 * Tells whoever sees the record. It runs inside the transaction that marks the file as reminded, so it is not queued and lets
 * every error through: the mark is then taken back with what was stored, and the next morning tries again. Push goes out after
 * the commit.
 */
final class TellAboutExpiry
{
    public function __construct(private readonly Notify $notify) {}

    public function handle(AttachmentExpiring $event): void
    {
        $this->notify->handle(AttachmentNotifications::EXPIRING, $event->attachmentId, $event->expiresOn);
    }
}
