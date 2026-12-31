<?php

namespace App\Modules\TimeTracking\Support;

use App\Modules\Contacts\Support\BaseTotals;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\WorkPrice;
use App\Modules\TimeTracking\Models\TimeEntry;
use Illuminate\Database\Eloquent\Builder;

/** The `meta.totals` of a list of time: all entries its filters match, on any page. */
final class TimeTotals
{
    public function __construct(private readonly BillableWork $work, private readonly BaseTotals $base, private readonly WorkspaceContext $context) {}

    /**
     * @param  Builder<TimeEntry>  $entries  filtered, without an order
     * @return array<string, mixed> `TimeTotals` in the contract
     */
    public function of(Builder $entries): array
    {
        $sums = (clone $entries)->toBase()->selectRaw('coalesce(sum(minutes), 0) as minutes, coalesce(sum(minutes) filter (where is_billable), 0) as billable')->first();
        $open = self::notInvoiced((clone $entries), $this->work);

        // Hours and what they are worth say what an hour costs, and that is for who may see the project.
        $seesPrices = $this->context->can('projects.view');
        // The price of an hour is that of the project, so the hours are too: as they would come on one invoice each.
        $worth = [];
        foreach (Project::query()->whereKey($seesPrices ? array_keys($open) : [])->whereNotNull('hourly_rate_amount')->get() as $project) {
            $price = $project->hourly_rate === null ? null : WorkPrice::of(WorkPrice::hours($open[$project->id]), $project->hourly_rate);
            if ($price !== null) {
                $worth[] = $price;
            }
        }
        $total = $this->base->of(['worth' => $worth]);

        return [
            'minutes' => (int) $sums?->minutes,
            'billable_minutes' => (int) $sums?->billable,
            'not_invoiced_minutes' => array_sum($open),
            'not_invoiced_worth' => $seesPrices ? $total['totals']['worth'] : null,
            'is_converted' => $total['is_converted'],
            'unconverted_currencies' => $total['unconverted_currencies'],
        ];
    }

    /**
     * Billable time on no invoice.
     *
     * @param  Builder<TimeEntry>  $entries
     * @return array<string, int> minutes by project
     */
    public static function notInvoiced(Builder $entries, BillableWork $work): array
    {
        $entries->billable();
        $work->whereInvoiced($entries, 'time_entries.id', invoiced: false);

        return $entries->toBase()->groupBy('project_id')->selectRaw('project_id, sum(minutes) as minutes')->pluck('minutes', 'project_id')->map(fn (mixed $minutes): int => (int) $minutes)->all();
    }
}
