<?php

namespace App\Modules\Categories\Http\Controllers;

use App\Modules\Categories\Actions\DeleteTag;
use App\Modules\Categories\Actions\SaveTag;
use App\Modules\Categories\Http\Requests\ListTagsRequest;
use App\Modules\Categories\Http\Requests\SaveTagRequest;
use App\Modules\Categories\Http\Resources\TagResource;
use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class TagController
{
    public function index(ListTagsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Tag::class);

        $query = Tag::query()->withExists('links')->orderBy('name_key');
        if (($pattern = $request->pattern()) !== null) {
            $query->where('name_key', 'like', $pattern);
        }

        return CursorPage::respond($query, $request, TagResource::class);
    }

    public function show(string $id): TagResource
    {
        $tag = Tag::query()->findOrFail($id);
        Gate::authorize('view', $tag);

        return new TagResource($tag);
    }

    public function store(SaveTagRequest $request, SaveTag $save): JsonResponse
    {
        Gate::authorize('create', Tag::class);

        return (new TagResource($save->handle(null, $request->string('name')->toString())))->response()->setStatusCode(201);
    }

    public function update(SaveTagRequest $request, string $id, SaveTag $save): TagResource
    {
        $tag = Tag::query()->findOrFail($id);
        Gate::authorize('update', $tag);

        return new TagResource($save->handle($tag, $request->string('name')->toString()));
    }

    public function destroy(string $id, DeleteTag $delete): Response
    {
        $tag = Tag::query()->findOrFail($id);
        Gate::authorize('delete', $tag);
        $delete->handle($tag);

        return response()->noContent();
    }
}
