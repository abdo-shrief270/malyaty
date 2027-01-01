<?php

namespace App\Modules\Projects;

use App\Modules\Contacts\Events\DueSettledAmountChanged;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Projects\Listeners\FollowMilestoneDue;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\EntryProjects;
use App\Modules\Projects\Support\ProjectUsage;
use App\Modules\Projects\Widgets\ActiveProjects;
use App\Modules\Reports\Support\ReportGroup;
use App\Modules\Reports\Support\ReportGroups;
use App\Modules\Transactions\Support\Dimensions;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add to these from their own providers.
        $this->app->singleton(ProjectUsage::class);
        $this->app->singleton(BillableWork::class);
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log, and the second one is the origin of dues.
        Relation::morphMap(['project' => Project::class, 'project_milestone' => Milestone::class]);

        $this->app->make(Dimensions::class)->register('project_id', fn (array $ids, array $current) => $this->app->make(EntryProjects::class)->many($ids));
        $this->app->make(ContactUsage::class)->register('projects', fn (string $id): bool => Project::query()->where('contact_id', $id)->exists());
        Event::listen(DueSettledAmountChanged::class, FollowMilestoneDue::class);
        $this->app->make(WidgetSources::class)->register('projects_active', ActiveProjects::class);
        $this->app->make(ReportGroups::class)->register(new ReportGroup(
            'project', 'projects::reports.group', 'projects::reports.none', 'transaction_lines.project_id',
            fn (array $ids): array => Project::query()->whereKey($ids)->pluck('name', 'id')->all(),
            ['projects.view', 'transactions.view'], 'projects',
        ));
    }
}
