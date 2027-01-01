<?php

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Support\Activity;
use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Http\JsonResponse;

final class ActivityController
{
    public function __construct(private readonly Activity $activity) {}

    /** As the panel finds a user: suspended ones too, not the row a deleted account leaves behind. */
    public function user(string $id): JsonResponse
    {
        return new JsonResponse(['data' => $this->activity->ofUser(User::withTrashed()->whereNull('purged_at')->findOrFail($id))]);
    }

    public function workspace(string $id): JsonResponse
    {
        return new JsonResponse(['data' => $this->activity->ofWorkspace(Workspace::withTrashed()->findOrFail($id))]);
    }
}
