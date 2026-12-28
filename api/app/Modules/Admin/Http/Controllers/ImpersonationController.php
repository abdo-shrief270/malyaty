<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Actions\StartImpersonation;
use App\Modules\Admin\Actions\StopImpersonation;
use App\Modules\Admin\Http\Middleware\GuardImpersonation;
use App\Modules\Admin\Http\Requests\StartImpersonationRequest;
use App\Modules\Admin\Http\Resources\ImpersonationResource;
use App\Modules\Admin\Support\ImpersonationSession;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `store` is a route of the panel (/admin/impersonations). `show` and `destroy` are not: once the session is the
 * user's, the panel's routes refuse it, so the way back lives at /impersonation.
 */
final class ImpersonationController
{
    public function store(StartImpersonationRequest $request, StartImpersonation $start): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $user = User::withTrashed()->whereNull('purged_at')->findOrFail($request->string('user_id')->toString());

        $impersonation = $start->handle($request, $admin, $user, $request->string('reason')->toString());

        return (new ImpersonationResource($impersonation))
            ->redirectingTo((string) config('admin.impersonation.redirect_to', '/app'))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, ImpersonationSession $sessions): ImpersonationResource
    {
        $impersonation = $sessions->current($request)
            ?? throw ApiException::make(404, 'not_impersonating', __('admin::errors.not_impersonating'));

        return new ImpersonationResource($impersonation);
    }

    public function destroy(Request $request, StopImpersonation $stop): Response
    {
        $stop->handle($request);

        return response()->noContent()->header(GuardImpersonation::ENDED_HEADER, GuardImpersonation::ENDED_ADMIN);
    }
}
