<?php

namespace App\Modules\Categories\Http\Controllers;

use App\Modules\Categories\Actions\CreateCategory;
use App\Modules\Categories\Actions\DeleteCategory;
use App\Modules\Categories\Actions\ReorderCategories;
use App\Modules\Categories\Actions\UpdateCategory;
use App\Modules\Categories\Http\Requests\ListCategoriesRequest;
use App\Modules\Categories\Http\Requests\ReorderCategoriesRequest;
use App\Modules\Categories\Http\Requests\SaveCategoryRequest;
use App\Modules\Categories\Http\Resources\CategoryResource;
use App\Modules\Categories\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CategoryController
{
    /** The whole tree at once: a picker needs all of it, and Category::MAX_PER_WORKSPACE keeps it short. */
    public function index(ListCategoriesRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Category::class);

        $query = Category::query()->inTreeOrder()->withActiveChildrenOfOthers((string) $request->user()?->getAuthIdentifier());
        if (($kind = $request->kind()) !== null) {
            $query->where('categories.kind', $kind);
        }
        if (($archived = $request->isArchived()) !== null) {
            $query->where('categories.is_archived', $archived);
        }

        return CategoryResource::collection($query->get());
    }

    public function show(string $id): CategoryResource
    {
        $category = Category::query()->findOrFail($id);
        Gate::authorize('view', $category);

        return new CategoryResource($category);
    }

    public function store(SaveCategoryRequest $request, CreateCategory $create): JsonResponse
    {
        Gate::authorize('create', Category::class);

        return (new CategoryResource($create->handle([...$request->fields(), 'name' => $request->string('name')->toString()])))->response()->setStatusCode(201);
    }

    public function update(SaveCategoryRequest $request, string $id, UpdateCategory $update): CategoryResource
    {
        $category = Category::query()->findOrFail($id);
        $data = $request->fields();
        Gate::authorize(($data['is_archived'] ?? false) === true ? 'archive' : 'update', $category);

        return new CategoryResource($update->handle($category, $data));
    }

    public function destroy(string $id, DeleteCategory $delete): Response
    {
        $category = Category::query()->findOrFail($id);
        Gate::authorize('delete', $category);
        $delete->handle($category);

        return response()->noContent();
    }

    public function reorder(ReorderCategoriesRequest $request, ReorderCategories $reorder): AnonymousResourceCollection
    {
        Gate::authorize('reorder', Category::class);

        return CategoryResource::collection($reorder->handle($request->validated('ids')));
    }
}
