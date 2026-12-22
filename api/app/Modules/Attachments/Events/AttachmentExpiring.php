<?php

namespace App\Modules\Attachments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A warranty, contract or other file ends soon. Raised once per file and `expires_on`, `attachments.reminder_days`
 * days ahead (or on the first morning after the upload when the date is nearer), with the workspace bound.
 *
 * It carries ids only. The record may be private: a listener tells nobody who may not see it, so it asks
 * Support\AttachableTypes::visible() or the record's own `visibleTo` scope for each recipient.
 */
final readonly class AttachmentExpiring implements ShouldDispatchAfterCommit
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
