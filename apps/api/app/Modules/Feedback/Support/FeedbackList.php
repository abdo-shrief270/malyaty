<?php

namespace App\Modules\Feedback\Support;

use App\Modules\Admin\Support\Like;
use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Database\Eloquent\Builder;

/** The lists of messages: a person's own, the ideas everybody sees, and all of them for the panel. */
final class FeedbackList
{
    /**
     * @return Builder<FeedbackItem>
     */
    public function mine(User $user): Builder
    {
        return FeedbackItem::query()->where('user_id', $user->id)->withCount('votes');
    }

    /**
     * What an admin made public, most wanted first.
     *
     * @return Builder<FeedbackItem>
     */
    public function ideas(User $user): Builder
    {
        return FeedbackItem::query()->shared()
            ->withCount('votes')
            ->withExists(['votes as has_voted' => fn (Builder $votes) => $votes->where('user_id', $user->id)])
            ->orderByDesc('votes_count');
    }

    /**
     * @param  array{search?: string|null, status?: string|null, kind?: string|null, user_id?: string|null, sort?: array{0: string, 1: 'asc'|'desc'}|null}  $filters
     * @return Builder<FeedbackItem>
     */
    public function all(array $filters): Builder
    {
        $query = FeedbackItem::query()->withCount('votes')->with('user');

        foreach (['status', 'kind', 'user_id'] as $column) {
            if (($filters[$column] ?? null) !== null) {
                $query->where($column, $filters[$column]);
            }
        }

        if (($filters['search'] ?? null) !== null) {
            $like = Like::contains($filters['search']);
            $query->where(fn (Builder $query) => $query
                ->where('title', 'ilike', $like)
                ->orWhere('body', 'ilike', $like)
                ->orWhereIn('user_id', User::withTrashed()->select('id')->where(
                    fn (Builder $user) => $user->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like),
                )));
        }

        [$column, $direction] = $filters['sort'] ?? ['created_at', 'desc'];

        return $query->orderBy($column === 'votes' ? 'votes_count' : 'created_at', $direction);
    }
}
