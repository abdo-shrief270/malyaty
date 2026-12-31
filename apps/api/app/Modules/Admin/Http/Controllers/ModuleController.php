<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Actions\PauseModule;
use App\Modules\Admin\Actions\ResumeModule;
use App\Modules\Admin\Http\Requests\PauseModuleRequest;
use App\Modules\Admin\Support\ModuleOverview;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ModuleController
{
    /** Every feature module of the registry with the plans that include it and how many workspaces have it on. */
    public function index(ModuleOverview $modules): JsonResponse
    {
        return new JsonResponse(['data' => $modules->all(), 'meta' => ['workspaces' => $modules->openWorkspaces()]]);
    }

    public function pause(PauseModuleRequest $request, string $key, PauseModule $pause, ModuleOverview $modules): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $pause->handle($admin, $key, $request->message());

        return new JsonResponse(['data' => $modules->one($key)]);
    }

    public function resume(Request $request, string $key, ResumeModule $resume, ModuleOverview $modules): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $resume->handle($admin, $key);

        return new JsonResponse(['data' => $modules->one($key)]);
    }
}
