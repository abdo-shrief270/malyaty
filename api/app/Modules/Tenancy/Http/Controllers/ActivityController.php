<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Http\Resources\ActivityResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ActivityController
{
    private const array FILTERS = ['user_id', 'action', 'subject_type', 'subject_id'];

    /**
     * The workspace's activity log, newest first. It names what every member did, so it needs `tenancy.manage`.
     * Entries about a member's private rows are left out for everybody else, managers included.
     */
    public function index(Request $request, WorkspaceContext $context): JsonResponse
    {
        $context->authorize('tenancy.manage');

        $query = ActivityLog::query()
            ->visibleTo((string) $context->userId())
            ->leftJoin('users', 'users.id', '=', 'activity_log.user_id')
            ->select(['activity_log.*', 'users.name as user_name']);

        $filter = $request->query('filter');
        foreach (self::FILTERS as $field) {
            if (is_array($filter) && is_string($filter[$field] ?? null) && $filter[$field] !== '') {
                $query->where('activity_log.'.$field, $filter[$field]);
            }
        }

        return CursorPage::respond($query, $request, ActivityResource::class);
    }
}
