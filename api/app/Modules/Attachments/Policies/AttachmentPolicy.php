<?php

namespace App\Modules\Attachments\Policies;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Two keys to every door: the member's role holds `attachments.<action>`, and the record's own policy lets them see
 * (`view`) or change (`update`) the record. So whose file it is never matters, only whose record; and a file is never
 * easier to reach than its record. The record's policy needs `view` and `update`: without a policy nothing passes.
 */
final class AttachmentPolicy
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly AttachableTypes $types,
        private readonly Gate $gate,
    ) {}

    public function view(Authenticatable $user, Attachment $attachment): bool
    {
        return $this->context->can('attachments.view') && $this->types->visibleRecordOf($attachment, $user) !== null;
    }

    /** `$gate->authorize('create', [Attachment::class, $record])` */
    public function create(Authenticatable $user, Model $record): bool
    {
        return $this->context->can('attachments.create') && $this->mayChange($user, $record);
    }

    public function delete(Authenticatable $user, Attachment $attachment): bool
    {
        if (! $this->context->can('attachments.delete')) {
            return false;
        }
        $record = $this->types->visibleRecordOf($attachment, $user);

        return $record !== null && $this->mayChange($user, $record);
    }

    private function mayChange(Authenticatable $user, Model $record): bool
    {
        return $this->gate->forUser($user)->allows('update', $record);
    }
}
