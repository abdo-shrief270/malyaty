<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\ModuleOverview;
use Illuminate\Http\JsonResponse;

final class ModuleController
{
    /** Every feature module of the registry with the plans that include it and how many workspaces have it on. */
    public function index(ModuleOverview $modules): JsonResponse
    {
        return new JsonResponse(['data' => $modules->all(), 'meta' => ['workspaces' => $modules->openWorkspaces()]]);
    }
}
