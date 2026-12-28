<?php

namespace App\Modules\Entitlements\Http\Controllers;

use App\Modules\Entitlements\Actions\SaveUiPrefs;
use App\Modules\Entitlements\Http\Requests\SaveUiPrefsRequest;
use App\Modules\Entitlements\Http\Resources\UiPrefsResource;
use App\Modules\Entitlements\Models\UserUiPrefs;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/** A member's own arrangement of the app in this workspace. Needs no permission: it changes nothing for anybody else. */
final class UiPrefsController
{
    public function show(WorkspaceContext $context): UiPrefsResource
    {
        return new UiPrefsResource(UserUiPrefs::of((string) $context->userId()));
    }

    public function update(SaveUiPrefsRequest $request, WorkspaceContext $context, SaveUiPrefs $save): JsonResponse
    {
        $prefs = $save->handle((string) $context->userId(), $request->prefs());

        // Always 200: to the client the preferences were there before, with their defaults.
        return (new UiPrefsResource($prefs))->response()->setStatusCode(200);
    }
}
