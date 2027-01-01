<?php

namespace App\Modules\Feedback\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Actions\AnswerFeedback;
use App\Modules\Feedback\Actions\UpdateFeedback;
use App\Modules\Feedback\Http\Requests\ListFeedbackRequest;
use App\Modules\Feedback\Http\Requests\UpdateFeedbackRequest;
use App\Modules\Feedback\Http\Resources\AdminFeedbackDetailResource;
use App\Modules\Feedback\Http\Resources\AdminFeedbackResource;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Support\FeedbackList;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Support\TypedText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminFeedbackController
{
    public function index(ListFeedbackRequest $request, FeedbackList $list): JsonResponse
    {
        return CursorPage::respond($list->all($request->filters()), $request, AdminFeedbackResource::class);
    }

    /** What waits for an admin, of everybody or of one person: how many messages in each status, and the newest one nobody looked at yet. */
    public function summary(ListFeedbackRequest $request): JsonResponse
    {
        $userId = $request->filters()['user_id'];
        $items = FeedbackItem::query()->when($userId !== null, fn (Builder $query) => $query->where('user_id', $userId));
        $counts = $items->clone()->toBase()->selectRaw('status, count(*) as items')->groupBy('status')->pluck('items', 'status');
        $newest = $items->clone()->waiting()->orderByDesc('created_at')->orderByDesc('id')->first(['id', 'title', 'kind']);

        return new JsonResponse(['data' => [
            'counts' => array_map(fn (string $status): int => (int) $counts->get($status, 0), array_combine(FeedbackItem::STATUSES, FeedbackItem::STATUSES)),
            'waiting' => $items->waiting()->count(),
            'newest_new' => $newest?->only(['id', 'title', 'kind']),
        ]]);
    }

    public function show(string $id): AdminFeedbackDetailResource
    {
        return new AdminFeedbackDetailResource(FeedbackItem::query()->withCount('votes')->with(['user', 'workspace'])->findOrFail($id));
    }

    public function update(UpdateFeedbackRequest $request, string $id, UpdateFeedback $update): AdminFeedbackDetailResource
    {
        /** @var array{status?: string, is_public?: bool, admin_note?: string|null} $data */
        $data = $request->validated();
        $update->handle($this->admin($request), $id, $data);

        return $this->show($id);
    }

    public function answer(Request $request, string $id, AnswerFeedback $answer): AdminFeedbackDetailResource
    {
        $data = $request->validate(['answer' => ['required', 'bail', 'string', 'max:2000', TypedText::TEXT]]);
        $isEmailed = $answer->handle($this->admin($request), $id, (string) $data['answer']);

        return $this->show($id)->additional(['meta' => ['emailed' => $isEmailed]]);
    }

    private function admin(Request $request): User
    {
        /** @var User $admin */
        $admin = $request->user();

        return $admin;
    }
}
