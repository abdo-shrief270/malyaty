<?php

namespace App\Modules\Projects\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the client of a project was asked for and paid, its milestones and its time: the numbers beside each project in a list.
 * They are read for all projects of a page at once.
 *
 * What is owed for a project is owed in its currency: it cannot change once something is billed.
 *
 * @phpstan-type Numbers array{amounts: array{billed: Money, paid: Money, open: Money, overdue: Money, planned: Money}, milestone_counts: array{total: int, paid: int}, minutes: array{worked: int, billable: int}|null}
 */
final class ProjectNumbers
{
    public function __construct(private readonly BillableWork $work, private readonly ExchangeRates $rates) {}

    /**
     * @param  Builder<Project>  $projects
     */
    public function with(Builder $projects): void
    {
        $projects->afterQuery(fn (Collection $page) => $this->load($page));
    }

    /**
     * @param  Collection<int, Project>  $projects
     */
    public function load(Collection $projects): void
    {
        $ids = array_map(strval(...), array_values($projects->modelKeys()));
        if ($ids === []) {
            return;
        }

        $dues = Due::query()->toBase()->whereIn('project_id', $ids)->where('direction', Due::RECEIVABLE)->where('status', '<>', Due::CANCELLED)
            ->groupBy('project_id')->select('project_id')
            ->selectRaw('sum(amount)::text as billed, sum(settled_amount)::text as paid, sum(case when due_on < ? then amount - settled_amount else 0 end)::text as overdue', [$this->rates->today()])
            ->get()->keyBy('project_id');
        $milestones = Milestone::query()->toBase()->whereIn('project_id', $ids)->groupBy('project_id')->select('project_id')
            ->selectRaw("count(*) as total, count(*) filter (where status = 'paid') as paid, (sum(amount) filter (where status = 'planned'))::text as planned")
            ->get()->keyBy('project_id');
        $minutes = $this->work->minutes($ids);

        foreach ($projects as $project) {
            $due = $dues->get($project->id);
            $milestone = $milestones->get($project->id);
            $money = fn (mixed $amount): Money => Money::of((int) $amount, $project->currency);
            $project->numbers = [
                'amounts' => [
                    'billed' => $billed = $money($due?->billed),
                    'paid' => $paid = $money($due?->paid),
                    'open' => $billed->minus($paid),
                    'overdue' => $money($due?->overdue),
                    'planned' => $money($milestone?->planned),
                ],
                'milestone_counts' => ['total' => (int) $milestone?->total, 'paid' => (int) $milestone?->paid],
                'minutes' => $minutes[$project->id] ?? null,
            ];
        }
    }
}
