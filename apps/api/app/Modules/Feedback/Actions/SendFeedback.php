<?php

namespace App\Modules\Feedback\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Support\AppPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** A person tells us something. The row itself is the record of it: it belongs to no workspace and to no activity log. */
final class SendFeedback
{
    public const int A_DAY = 10;

    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  array{kind: string, title: string, body?: string|null, page?: string|null, workspace_id?: string|null}  $data
     * @param  string  $platform  what they wrote it on
     * @param  string  $locale  the language the app was in
     *
     * @throws ThrottleRequestsException
     * @throws ValidationException
     */
    public function handle(User $user, array $data, string $platform, string $locale): FeedbackItem
    {
        $workspaceId = $data['workspace_id'] ?? null;
        if ($workspaceId !== null && ! $this->isMember($user, $workspaceId)) {
            throw ValidationException::withMessages(['workspace_id' => __('feedback::errors.workspace_unknown')]);
        }

        // Counted first and looked at after, so that two requests at once are not both the last one.
        $key = 'feedback:'.$user->id;
        if (RateLimiter::hit($key, 86400) > self::A_DAY) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => max(1, RateLimiter::availableIn($key))]);
        }

        $page = $data['page'] ?? null;

        return FeedbackItem::query()->create([
            'user_id' => $user->id,
            'workspace_id' => $workspaceId,
            'kind' => $data['kind'],
            'title' => $data['title'],
            'body' => $data['body'] ?? null,
            'page' => $page === null ? null : AppPage::clean($page),
            'platform' => $platform,
            'locale' => $locale,
        ]);
    }

    /** The same answer for a workspace that is not there and for one of others. */
    private function isMember(User $user, string $workspaceId): bool
    {
        return $this->context->withoutTenancy(fn (): bool => WorkspaceMember::query()
            ->where('workspace_id', $workspaceId)->where('user_id', $user->id)->where('status', WorkspaceMember::ACTIVE)
            ->whereHas('workspace')->exists());
    }
}
