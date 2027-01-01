<?php

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Http\Resources\UserRef;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\UsageCounter;
use App\Modules\Entitlements\Support\Metrics;
use App\Modules\Entitlements\Support\PlanQuota;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the panel shows about one workspace: its plan, its usage against the plan's limits, its members and its
 * modules. Read inside the workspace, with tenancy on, through the same classes the workspace's own requests use.
 */
final class WorkspaceOverview
{
    public const string ENABLED = 'enabled';

    public const string AVAILABLE = 'available';

    public const string UNAVAILABLE = 'unavailable';

    public function __construct(
        private readonly Platform $platform,
        private readonly ModuleRegistry $modules,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly PlanQuota $quota,
        private readonly Metrics $metrics,
        private readonly PlanCatalog $catalog,
    ) {}

    /**
     * @return array{
     *     plan: Plan,
     *     usage: list<array<string, mixed>>,
     *     members: Collection<int, WorkspaceMember>,
     *     modules: list<array{key: string, core: bool, requires: list<string>, required_by: list<string>, workspace_types: list<string>, state: string, reason: string|null, switched_on: bool, enabled_via: string|null, enabled_by: string|null, enabled_at: string|null}>,
     * }
     */
    public function of(Workspace $workspace): array
    {
        return $this->platform->within($workspace, null, fn (): array => [
            'plan' => $this->entitlements->plan(),
            'usage' => $this->usage($workspace),
            'members' => WorkspaceMember::query()
                ->with(['user' => fn ($user) => $user->withTrashed(), 'role'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(),
            'modules' => $this->modules(),
        ]);
    }

    /**
     * Every metric: the ones the plan lists, as the workspace's own usage page shows them, and then the ones the
     * plan leaves out, which are counted all the same. Only here it also says what the plan has and what was given on top.
     *
     * @return list<array<string, mixed>>
     */
    private function usage(Workspace $workspace): array
    {
        $usage = array_column($this->quota->usage(), null, 'metric');

        foreach ($this->catalog->metricKeys() as $metric) {
            if (isset($usage[$metric])) {
                continue;
            }
            $period = $this->metrics->period($metric, $workspace);
            $usage[$metric] = [
                'metric' => $metric,
                'used' => $period === null
                    ? $this->metrics->count($metric)
                    : (int) UsageCounter::query()->where('metric', $metric)->where('period', $period)->value('value'),
                'limit' => null,
                'period' => $period === 'total' ? null : $period,
                'resets_on' => $this->metrics->resetsOn($metric, $workspace),
            ];
        }

        return array_map(fn (string $metric): array => [
            ...$usage[$metric],
            'plan_limit' => $this->entitlements->plan()->limit($metric),
            'allowance' => $this->allowance($metric),
        ], $this->metrics->sorted(array_keys($usage)));
    }

    /** @return array<string, mixed>|null the one that runs now */
    private function allowance(string $metric): ?array
    {
        $allowance = $this->entitlements->allowance($metric);

        return $allowance === null ? null : [
            'amount' => $allowance->amount,
            'until' => $allowance->until,
            'reason' => $allowance->reason,
            'given_by' => $allowance->givenBy === null ? null : UserRef::of($allowance->givenBy),
            'given_at' => $allowance->updated_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @return list<array{key: string, core: bool, requires: list<string>, required_by: list<string>, workspace_types: list<string>, state: string, reason: string|null, switched_on: bool, enabled_via: string|null, enabled_by: string|null, enabled_at: string|null}>
     */
    private function modules(): array
    {
        $modules = [];
        foreach ($this->modules->features() as $key => $manifest) {
            $row = $this->entitlements->row($key);
            $reason = $this->entitlements->unavailableBecause($manifest);
            $switchedOn = $manifest->alwaysOn() || $row !== null;

            $modules[] = [
                'key' => $key,
                'core' => $manifest->alwaysOn(),
                'requires' => $manifest->requires,
                'required_by' => array_values(array_filter($this->modules->dependantsOf($key), fn (string $dependant) => $this->entitlements->switchedOn($dependant))),
                'workspace_types' => $manifest->workspaceTypes,
                'state' => match (true) {
                    $reason !== null => self::UNAVAILABLE,
                    $switchedOn => self::ENABLED,
                    default => self::AVAILABLE,
                },
                'reason' => $reason,
                // Kept when the plan no longer has the module: it comes back on when a plan includes it again.
                'switched_on' => $switchedOn,
                'enabled_via' => $row?->enabled_via,
                'enabled_by' => $row?->enabled_by,
                'enabled_at' => $row?->enabled_at?->toIso8601ZuluString(),
            ];
        }

        return $modules;
    }
}
