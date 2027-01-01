<?php

namespace App\Modules\Admin\Support;

use App\Modules\Entitlements\Support\Metrics;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The open workspaces that used most of a limit in the running period. In one query for all of them, so it says in SQL what
 * WorkspaceEntitlements::limit() and PlanQuota::usage() say for one; a test holds them together. Run it inside
 * Platform::across(): it spans workspaces.
 */
final class NearLimit
{
    public const int PERCENT = 85;

    public function __construct(private readonly Metrics $metrics, private readonly PlanCatalog $catalog, private readonly Platform $platform) {}

    /** A row for each workspace and metric that is near: `workspace_id`, `metric`. */
    public function query(): Builder
    {
        // The day and the periods are those of each workspace's own timezone.
        $today = $periods = [];
        foreach (Workspace::query()->distinct()->pluck('timezone') as $timezone) {
            $today[$timezone] = Carbon::now($timezone)->toDateString();
            foreach ($this->catalog->metricKeys() as $metric) {
                $periods[$timezone][$metric] = $this->metrics->periodIn($metric, $timezone);
            }
        }

        // A plan without limits is stored as an empty list, not as an empty object.
        return DB::query()->fromRaw(<<<'SQL'
            (select w.id as workspace_id, l.metric
            from workspaces w
            join plans p on p.id = coalesce(
                (select s.plan_id from workspace_subscriptions s where s.workspace_id = w.id and s.status = 'active'),
                (select d.id from plans d where d.is_default))
            cross join lateral jsonb_each_text(case jsonb_typeof(p.limits) when 'object' then p.limits else '{}' end) as l (metric, plan_limit)
            left join usage_counters u on u.workspace_id = w.id and u.metric = l.metric and u.period = ?::jsonb -> w.timezone ->> l.metric
            left join workspace_allowances a on a.workspace_id = w.id and a.metric = l.metric and (a.until is null or a.until >= (?::jsonb ->> w.timezone)::date)
            cross join lateral (select case l.metric when 'members' then (select count(*) from workspace_members m where m.workspace_id = w.id) else u.value end as used) c
            where w.deleted_at is null and l.plan_limit is not null and c.used > 0
                and c.used * 100.0 >= (l.plan_limit::numeric + coalesce(a.amount, 0)) * ?) as near_limit
            SQL, [json_encode((object) $periods), json_encode((object) $today), self::PERCENT]);
    }

    /** @return array<string, list<string>> the metrics of each workspace that is near one */
    public function byWorkspace(): array
    {
        $near = [];
        foreach ($this->query()->get() as $row) {
            $near[(string) $row->workspace_id][] = (string) $row->metric;
        }

        return array_map($this->metrics->sorted(...), $near);
    }

    /** @return array{workspaces: int, metrics: list<array{metric: string, workspaces: int}>} for the overview */
    public function counts(): array
    {
        // The row without a metric is for all of them: a workspace that is near two limits is one workspace.
        $counts = $this->platform->across(fn () => $this->query()->selectRaw('metric, count(distinct workspace_id) as workspaces')
            ->groupByRaw('grouping sets ((metric), ())')->pluck('workspaces', 'metric'));

        return [
            'workspaces' => (int) $counts->pull(''),
            'metrics' => array_map(
                fn (string $metric): array => ['metric' => $metric, 'workspaces' => (int) $counts[$metric]],
                $this->metrics->sorted(array_map(strval(...), array_keys($counts->all()))),
            ),
        ];
    }
}
