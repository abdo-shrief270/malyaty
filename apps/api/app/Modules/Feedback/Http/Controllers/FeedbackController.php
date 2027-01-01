<?php

namespace App\Modules\Feedback\Http\Controllers;

use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Actions\DeleteFeedback;
use App\Modules\Feedback\Actions\SendFeedback;
use App\Modules\Feedback\Actions\VoteForIdea;
use App\Modules\Feedback\Http\Requests\SendFeedbackRequest;
use App\Modules\Feedback\Http\Resources\FeedbackItemResource;
use App\Modules\Feedback\Http\Resources\IdeaResource;
use App\Modules\Feedback\Support\FeedbackList;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class FeedbackController
{
    public function __construct(private readonly FeedbackList $list) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['scope' => ['sometimes', 'string', Rule::in(['mine', 'ideas'])]]);
        $user = $this->user($request);

        return $request->query('scope') === 'ideas'
            ? CursorPage::respond($this->list->ideas($user), $request, IdeaResource::class)
            : CursorPage::respond($this->list->mine($user), $request, FeedbackItemResource::class);
    }

    public function store(SendFeedbackRequest $request, SendFeedback $send): JsonResponse
    {
        /** @var array{kind: string, title: string, body?: string|null, page?: string|null, workspace_id?: string|null} $data */
        $data = $request->validated();
        $user = $this->user($request);
        $platform = CompleteSignIn::currentDevice($request, $user)->platform ?? 'web';

        return (new FeedbackItemResource($send->handle($user, $data, $platform, app()->getLocale())))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, string $id, DeleteFeedback $delete): Response
    {
        $delete->handle($this->user($request), $id);

        return response()->noContent();
    }

    public function vote(Request $request, string $id, VoteForIdea $vote): IdeaResource
    {
        $vote->handle($this->user($request), $id, wants: true);

        return $this->idea($request, $id);
    }

    public function unvote(Request $request, string $id, VoteForIdea $vote): IdeaResource
    {
        $vote->handle($this->user($request), $id, wants: false);

        return $this->idea($request, $id);
    }

    private function idea(Request $request, string $id): IdeaResource
    {
        return new IdeaResource($this->list->ideas($this->user($request))->findOrFail($id));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
