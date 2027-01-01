<?php

namespace App\Modules\Feedback\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Models\FeedbackVote;
use Illuminate\Support\Facades\DB;

/** Says that a person wants an idea too, or takes that back. Doing either twice changes nothing. */
final class VoteForIdea
{
    public function handle(User $user, string $id, bool $wants): void
    {
        DB::transaction(function () use ($user, $id, $wants): void {
            // Held, so that it is not deleted or hidden in between.
            $idea = FeedbackItem::query()->shared()->sharedLock()->findOrFail($id);
            $vote = ['item_id' => $idea->id, 'user_id' => $user->id];

            $wants ? FeedbackVote::query()->firstOrCreate($vote) : FeedbackVote::query()->where($vote)->delete();
        });
    }
}
