<?php

namespace App\Modules\Goals\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Goals\Http\Resources\GoalResource;
use App\Modules\Goals\Models\Goal;

/** `GoalsWidget` in the contract. */
final class GoalsWidget implements WidgetSource
{
    private const int GOALS = 4;

    public function data(): mixed
    {
        $active = Goal::query()->where('status', Goal::ACTIVE);

        return ['goals' => GoalResource::collection(GoalResource::load($active->clone())->orderBy('sort_key')->orderBy('id')->limit(self::GOALS)->get()), 'count' => $active->count()];
    }
}
