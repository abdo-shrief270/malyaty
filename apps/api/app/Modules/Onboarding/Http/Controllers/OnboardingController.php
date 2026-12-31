<?php

namespace App\Modules\Onboarding\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Onboarding\Actions\CompleteOnboarding;
use App\Modules\Onboarding\Actions\InterpretAnswer;
use App\Modules\Onboarding\Http\Requests\CompleteRequest;
use App\Modules\Onboarding\Http\Requests\InterpretRequest;
use App\Modules\Tenancy\Http\Resources\WorkspaceResource;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OnboardingController
{
    public function interpret(InterpretRequest $request, InterpretAnswer $interpret): JsonResponse
    {
        return new JsonResponse(['data' => $interpret->handle(
            $this->user($request),
            $request->string('question')->toString(),
            $request->string('text')->toString(),
            $request->validated('answers') ?? [],
            app()->getLocale(),
        )]);
    }

    public function complete(CompleteRequest $request, CompleteOnboarding $complete, WorkspaceContext $context): JsonResponse
    {
        $user = $this->user($request);
        [$workspace, $modules] = $complete->handle($user, $request->answers());
        $member = $context->runAs($workspace, fn () => WorkspaceMember::query()->where('user_id', $user->id)->with(['workspace', 'role'])->firstOrFail());

        return (new WorkspaceResource($member))->additional(['meta' => ['modules_enabled' => $modules]])->response()->setStatusCode(201);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
