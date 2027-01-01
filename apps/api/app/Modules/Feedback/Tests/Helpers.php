<?php

use App\Modules\Auth\Models\User;
use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Models\FeedbackVote;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

require_once __DIR__.'/../../Admin/Tests/Helpers.php';

/** The app of this person, in no workspace. */
function appOf(User $user): TestCase
{
    Auth::forgetGuards();

    return adminTest()->flushHeaders()->actingAs($user, 'sanctum');
}

/**
 * A message as it lies in the database.
 *
 * @param  array<string, mixed>  $attributes
 */
function messageOf(?User $user = null, array $attributes = []): FeedbackItem
{
    return FeedbackItem::query()->forceCreate([
        'user_id' => ($user ?? User::factory()->create())->id, 'kind' => 'bug', 'title' => 'It does not open', 'platform' => 'web', 'locale' => 'en', ...$attributes,
    ]);
}

/** An idea that everybody sees, wanted by so many. */
function ideaOf(?User $user = null, int $votes = 0, string $title = 'One budget for two'): FeedbackItem
{
    $idea = messageOf($user, ['kind' => 'idea', 'title' => $title, 'is_public' => true]);
    foreach (User::factory()->count($votes)->create() as $voter) {
        FeedbackVote::query()->create(['item_id' => $idea->id, 'user_id' => $voter->id]);
    }

    return $idea;
}
