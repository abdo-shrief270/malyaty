<?php

namespace App\Modules\Transactions\Http\Controllers;

use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Actions\DeleteTemplate;
use App\Modules\Transactions\Actions\SaveTemplate;
use App\Modules\Transactions\Actions\UseTemplate;
use App\Modules\Transactions\Http\Requests\ListTemplatesRequest;
use App\Modules\Transactions\Http\Requests\SaveTemplateRequest;
use App\Modules\Transactions\Http\Resources\TransactionResource;
use App\Modules\Transactions\Http\Resources\TransactionTemplateResource;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class TemplateController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListTemplatesRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', TransactionTemplate::class);

        return CursorPage::respond(
            $request->filter(TransactionTemplate::query()->visibleTo((string) $this->context->userId()))->orderBy('sort'),
            $request,
            TransactionTemplateResource::class,
        );
    }

    public function show(string $id): TransactionTemplateResource
    {
        $template = $this->template($id);
        Gate::authorize('view', $template);

        return new TransactionTemplateResource($template);
    }

    public function store(SaveTemplateRequest $request, SaveTemplate $save): JsonResponse
    {
        Gate::authorize('create', TransactionTemplate::class);

        return (new TransactionTemplateResource($save->handle(null, $request->fields())))->response()->setStatusCode(201);
    }

    public function update(SaveTemplateRequest $request, string $id, SaveTemplate $save): TransactionTemplateResource
    {
        $template = $this->template($id);
        $data = $request->fields();
        Gate::authorize('update', $template);
        if (($data['is_shared'] ?? ! $template->isPrivate()) === $template->isPrivate()) {
            Gate::authorize('share', $template);
        }

        return new TransactionTemplateResource($save->handle($template, $data));
    }

    public function destroy(string $id, DeleteTemplate $delete): Response
    {
        $template = $this->template($id);
        Gate::authorize('delete', $template);
        $delete->handle($template);

        return response()->noContent();
    }

    public function use(Request $request, string $id, UseTemplate $use): JsonResponse
    {
        $template = $this->template($id);
        Gate::authorize('view', $template);
        Gate::authorize('create', Transaction::class);

        return (new TransactionResource($use->handle($template, $request->all())))->response()->setStatusCode(201);
    }

    /** Somebody else's own template is not there: 404, as for an id that does not exist. */
    private function template(string $id): TransactionTemplate
    {
        return TransactionTemplate::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
    }
}
