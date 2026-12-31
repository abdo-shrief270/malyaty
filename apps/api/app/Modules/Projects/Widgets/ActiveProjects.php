<?php

namespace App\Modules\Projects\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Projects\Http\Resources\ProjectResource;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\ProjectNumbers;
use Illuminate\Http\Request;

/** `ActiveProjectsWidget` in the contract: the first page of the list. */
final class ActiveProjects implements WidgetSource
{
    public function __construct(private readonly ProjectNumbers $numbers) {}

    public function data(): mixed
    {
        $projects = Project::query()->where('status', Project::ACTIVE)->with('contact');

        return CursorPage::respond(tap($projects, $this->numbers->with(...)), new Request(['limit' => '5']), ProjectResource::class)->getData();
    }
}
