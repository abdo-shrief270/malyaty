<?php

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Actions\ReportAnswer;
use App\Modules\Assistant\Http\Requests\ReportRequest;
use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\Response;

/** A member tells us that Claude wrote something offensive or wrong to them. */
final class ReportController
{
    public function __invoke(ReportRequest $request, WorkspaceContext $context, ReportAnswer $report): Response
    {
        $context->authorize('assistant.view');
        /** @var User $user */
        $user = $request->user();
        /** @var array{message_id?: string|null, month?: string|null, reason: string, note?: string|null} $data */
        $data = $request->validated();
        $report->handle($user, $data, CompleteSignIn::currentDevice($request, $user)->platform ?? 'web');

        return response()->noContent();
    }
}
