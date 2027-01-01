<?php

namespace App\Modules\Goals\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `goal.reached` (docs/01-architecture.md §16): what was put in is the target now, or more. Each time it gets there, so again after it
 * fell below. After the commit. A goal is shared, so every member with `goals.view` may be told.
 */
final readonly class GoalReached implements ShouldDispatchAfterCommit
{
    public const string NAME = 'goal.reached';

    public function __construct(public string $workspaceId, public string $goalId) {}
}
