<?php

namespace App\Modules\Attachments\Events;

/**
 * A warranty, contract or other file ends soon. Raised once per file and `expires_on`, `attachments.reminder_days`
 * days ahead (or on the first morning after the upload when the date is nearer), with the workspace bound.
 *
 * It is raised inside the transaction that marks the file as reminded: a listener that throws takes the mark back, and
 * the reminder is raised again the next morning. So a listener stores its notification there and then, and sends it
 * after the commit (see README.md).
 *
 * It carries ids only. The record may be private: a listener tells nobody who may not see it, so it asks
 * Support\AttachableTypes::visible() or the record's own `visibleTo` scope for each recipient.
 */
final readonly class AttachmentExpiring
{
    public function __construct(
        public string $workspaceId,
        public string $attachmentId,
        public string $attachableType,
        public string $attachableId,
        public string $kind,
        public string $expiresOn,
        public string $uploadedBy,
    ) {}
}
