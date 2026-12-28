<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Requests\ListAuditLogRequest;
use App\Modules\Admin\Http\Resources\AdminAuditEntryResource;
use App\Modules\Admin\Support\AuditLogList;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;

final class AuditLogController
{
    public function index(ListAuditLogRequest $request, AuditLogList $entries): JsonResponse
    {
        return CursorPage::respond($entries->query($request->filters()), $request, AdminAuditEntryResource::class);
    }
}
