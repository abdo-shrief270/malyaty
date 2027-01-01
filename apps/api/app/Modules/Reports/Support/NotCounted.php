<?php

namespace App\Modules\Reports\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\SystemCategories;

/**
 * The categories whose lines are neither income nor spending: money lent, borrowed, paid back, or paid for others
 * (Categories\Support\SystemCategory). Most workspaces have none, and then no query is slower for them.
 */
final class NotCounted
{
    public function __construct(private readonly SystemCategories $system) {}

    /** @return list<string> */
    public function ids(): array
    {
        return array_values(Category::query()->whereIn('system_key', $this->system->notCounted())->pluck('id')->all());
    }
}
