<?php

namespace App\Modules\Attachments\Http\Controllers;

use App\Modules\Attachments\Actions\AddAttachment;
use App\Modules\Attachments\Actions\DeleteAttachment;
use App\Modules\Attachments\Http\Requests\StoreAttachmentRequest;
use App\Modules\Attachments\Http\Resources\AttachmentResource;
use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class AttachmentController
{
    public function __construct(private readonly WorkspaceContext $context, private readonly AttachableTypes $types) {}

    public function store(StoreAttachmentRequest $request, AddAttachment $add): JsonResponse
    {
        $this->context->authorize('attachments.create');

        $user = $this->user($request);
        $record = $this->types->visible($request->string('attachable_type')->toString(), $request->string('attachable_id')->toString(), $user)
            ?? throw AddAttachment::recordUnknown();
        $this->types->ensureNotPaused($this->types->aliasOf($record));
        Gate::authorize('create', [Attachment::class, $record]);

        $file = $request->upload();
        $attachment = $add->handle(
            $record,
            $file,
            $file->getClientOriginalName(),
            $request->string('kind')->toString(),
            $user->id,
            $request->expiresOn(),
        );

        return (new AttachmentResource($attachment))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $id): AttachmentResource
    {
        $this->context->authorize('attachments.view');

        return new AttachmentResource($this->find($request, $id));
    }

    public function destroy(Request $request, string $id, DeleteAttachment $delete): Response
    {
        $this->context->authorize('attachments.delete');

        $attachment = $this->find($request, $id);
        Gate::authorize('delete', $attachment);
        $delete->handle($attachment);

        return response()->noContent();
    }

    /** 404 for a file that does not exist, is in another workspace, or is on a record the member may not see. */
    private function find(Request $request, string $id): Attachment
    {
        $attachment = preg_match('/^[0-9a-z]{26}$/', $id) === 1 ? Attachment::query()->find($id) : null;

        if ($attachment === null || $this->types->visibleRecordOf($attachment, $this->user($request)) === null) {
            throw ApiException::notFound();
        }
        $this->types->ensureNotPaused($attachment->attachable_type);

        return $attachment;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
