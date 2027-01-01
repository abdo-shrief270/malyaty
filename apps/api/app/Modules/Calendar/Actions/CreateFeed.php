<?php

namespace App\Modules\Calendar\Actions;

use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Activity\ImpersonationContext;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Makes a feed for the acting member. Its token is in the answer and nowhere else. */
final class CreateFeed
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ImpersonationContext $impersonation, private readonly ActivityLogger $activity) {}

    /**
     * @param  array{name?: string, include?: list<string>, shows_amounts?: bool}  $data  needs `name`
     * @return array{feed: CalendarFeed, token: string}
     */
    public function handle(array $data): array
    {
        // The address would go on working after support has signed out.
        if ($this->impersonation->impersonationId() !== null) {
            throw ApiException::forbidden('impersonation_forbidden', __('calendar::errors.impersonation_forbidden'));
        }

        return DB::transaction(function () use ($data): array {
            [$workspaceId, $userId] = [$this->context->requireId(), (string) $this->context->userId()];
            // One after the other, so that two at once do not both take the last place.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["calendar-feeds:{$workspaceId}:{$userId}"]);
            if (CalendarFeed::query()->visibleTo($userId)->count() >= CalendarFeed::MAX) {
                throw ApiException::conflict('feed_limit_reached', __('calendar::errors.feed_limit_reached'));
            }

            // The workspace is in it, because a phone sends nothing else. What follows is the secret, of 238 bits.
            $token = $workspaceId.Str::random(40);
            $feed = CalendarFeed::query()->create([
                'include' => CalendarFeed::INCLUDE,
                ...$data,
                'user_id' => $userId,
                'member_id' => WorkspaceMember::query()->where('user_id', $userId)->firstOrFail()->id,
                'token_hash' => CalendarFeed::hash($token),
            ]);
            $this->activity->record('calendar_feed.created', $feed, $feed->only(['name', 'include', 'shows_amounts']));

            return ['feed' => $feed, 'token' => $token];
        });
    }
}
