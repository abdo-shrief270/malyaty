<?php

namespace App\Modules\Operations\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Operations\Actions\RemoveFailedTask;
use App\Modules\Operations\Actions\RetryFailedTasks;
use App\Modules\Operations\Http\Resources\FailedTaskResource;
use App\Modules\Operations\Models\FailedTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class FailedTaskController
{
    public function index(Request $request): JsonResponse
    {
        return CursorPage::respond(FailedTask::query()->orderByDesc('failed_at'), $request, FailedTaskResource::class, ['total' => FailedTask::query()->count()]);
    }

    public function retry(Request $request, string $id, RetryFailedTasks $retry): Response
    {
        $retry->one($this->admin($request), $id);

        return response()->noContent();
    }

    public function retryAll(Request $request, RetryFailedTasks $retry): JsonResponse
    {
        return new JsonResponse(['data' => ['retried' => $retry->all($this->admin($request)), 'left' => FailedTask::query()->count()]]);
    }

    public function destroy(Request $request, string $id, RemoveFailedTask $remove): Response
    {
        $remove->handle($this->admin($request), $id);

        return response()->noContent();
    }

    private function admin(Request $request): User
    {
        /** @var User $admin */
        $admin = $request->user();

        return $admin;
    }
}
