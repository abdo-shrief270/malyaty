<?php

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Actions\DeleteConversation;
use App\Modules\Assistant\Actions\SendMessage;
use App\Modules\Assistant\Http\Requests\SendMessageRequest;
use App\Modules\Assistant\Http\Resources\ConversationResource;
use App\Modules\Assistant\Models\Conversation;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** The member's own chats. One of somebody else is not found, whatever the role. */
final class ConversationController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $this->context->authorize('assistant.view');

        return CursorPage::respond(Conversation::query()->of($this->userId())->orderByDesc('last_message_at'), $request, ConversationResource::class);
    }

    public function show(string $id): ConversationResource
    {
        $this->context->authorize('assistant.view');

        return ConversationResource::whole($this->conversation($id));
    }

    public function store(SendMessageRequest $request, SendMessage $send): JsonResponse
    {
        $this->context->authorize('assistant.view');

        return ConversationResource::whole($send->handle($this->userId(), null, $request->string('text')->toString(), $request->key(), $request->photo()))->response()->setStatusCode(201);
    }

    public function send(SendMessageRequest $request, string $id, SendMessage $send): ConversationResource
    {
        $this->context->authorize('assistant.view');

        return ConversationResource::whole($send->handle($this->userId(), $this->conversation($id), $request->string('text')->toString(), $request->key(), $request->photo()));
    }

    public function destroy(string $id, DeleteConversation $delete): Response
    {
        $this->context->authorize('assistant.view');
        $delete->handle($this->conversation($id));

        return response()->noContent();
    }

    private function conversation(string $id): Conversation
    {
        return Conversation::query()->of($this->userId())->findOrFail(Str::lower($id));
    }

    private function userId(): string
    {
        return (string) $this->context->userId();
    }
}
