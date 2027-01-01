<?php

namespace App\Modules\Entitlements\Support;

use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Counts usage against the limits of the workspace (docs/04-modules-and-onboarding.md §7): those of its plan, and what a
 * super-admin gave on top (WorkspaceEntitlements::limit()).
 */
final class PlanQuota implements Quota
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly Metrics $metrics,
    ) {}

    public function consume(string $metric, int $amount = 1): void
    {
        if ($amount < 0) {
            throw new InvalidArgumentException('Usage cannot be consumed by a negative amount; use release().');
        }

        $workspace = $this->context->requireWorkspace();
        $period = $this->metrics->period($metric, $workspace)
            ?? throw new InvalidArgumentException("[{$metric}] is counted from its rows; check it with ensureRoom().");
        $limit = $this->entitlements->limit($metric);

        // One statement decides and counts, so two requests at the limit cannot both get through.
        $counted = DB::transaction(function () use ($workspace, $metric, $period, $amount, $limit): int {
            DB::table('usage_counters')->insertOrIgnore([
                'id' => Str::lower((string) Str::ulid()),
                'workspace_id' => $workspace->workspaceId(),
                'metric' => $metric,
                'period' => $period,
                'value' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return UsageCounter::query()
                ->where('metric', $metric)
                ->where('period', $period)
                ->when($limit !== null, fn ($query) => $query->whereRaw('value + ? <= ?', [$amount, $limit]))
                ->increment('value', $amount);
        });

        if ($counted === 0) {
            throw ApiException::quotaExceeded($metric, $this->metrics->resetsOn($metric, $workspace));
        }
    }

    public function ensureRoom(string $metric, int $current, int $adding = 1): void
    {
        $limit = $this->entitlements->limit($metric);

        if ($limit !== null && $current + $adding > $limit) {
            throw ApiException::quotaExceeded($metric, $this->metrics->resetsOn($metric, $this->context->requireWorkspace()));
        }
    }

    public function release(string $metric, int $amount = 1): void
    {
        $workspace = $this->context->requireWorkspace();
        $period = $this->metrics->period($metric, $workspace);
        if ($period === null || $amount <= 0) {
            return;
        }

        // Never below zero, whatever was counted before.
        DB::update(
            'update usage_counters set value = greatest(value - ?, 0), updated_at = ? where workspace_id = ? and metric = ? and period = ?',
            [$amount, now(), $workspace->workspaceId(), $metric, $period],
        );
    }

    /**
     * Usage against every limit of the plan, for GET /usage and the capabilities.
     *
     * @return list<array{metric: string, used: int, limit: int|null, period: string|null, resets_on: string|null}>
     */
    public function usage(): array
    {
        $workspace = $this->context->requireWorkspace();
        $limits = $this->entitlements->plan()->limits;

        $periods = [];
        foreach (array_keys($limits) as $metric) {
            $periods[$metric] = $this->metrics->period($metric, $workspace);
        }
        $counters = UsageCounter::query()
            ->whereIn('metric', array_keys($limits))
            ->whereIn('period', array_values(array_filter($periods)))
            ->get()
            ->keyBy(fn (UsageCounter $counter) => $counter->metric.'|'.$counter->period);

        $usage = [];
        foreach ($this->metrics->sorted(array_keys($limits)) as $metric) {
            $period = $periods[$metric];
            $usage[] = [
                'metric' => $metric,
                'used' => $period === null ? $this->metrics->count($metric) : ($counters->get($metric.'|'.$period)->value ?? 0),
                'limit' => $this->entitlements->limit($metric),
                'period' => $period === 'total' ? null : $period,
                'resets_on' => $this->metrics->resetsOn($metric, $workspace),
            ];
        }

        return $usage;
    }
}
