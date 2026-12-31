<?php

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Actions\ConfirmAction;
use App\Modules\Assistant\Actions\DismissAction;
use App\Modules\Assistant\Http\Requests\ConfirmActionRequest;
use App\Modules\Assistant\Http\Resources\ActionResource;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Str;

/** What the member does with a card. */
final class ActionController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function confirm(ConfirmActionRequest $request, string $id, ConfirmAction $confirm): ActionResource
    {
        $this->context->authorize('assistant.view');
        /** @var User $user */
        $user = $request->user();

        return new ActionResource($confirm->handle($user, Str::lower($id), $request->revision()));
    }

    public function dismiss(string $id, DismissAction $dismiss): ActionResource
    {
        $this->context->authorize('assistant.view');

        return new ActionResource($dismiss->handle((string) $this->context->userId(), Str::lower($id)));
    }
}
