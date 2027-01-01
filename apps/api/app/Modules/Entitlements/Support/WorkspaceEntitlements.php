<?php

namespace App\Modules\Entitlements\Support;

use App\Modules\Entitlements\Models\ModulePause;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Models\WorkspaceAllowance;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Entitlements\Models\WorkspaceSubscription;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/**
 * The plan of the bound workspace, its limits and the modules it has on: the first two layers of "who sees what"
 * (docs/01-architecture.md §3). Read once per workspace and remembered until something changes them.
 */
final class WorkspaceEntitlements implements ModuleGate
{
    public const string REASON_PLAN = 'plan';

    public const string REASON_TYPE = 'workspace_type';

    /** @var array<string, array{plan: Plan, on: array<string, WorkspaceModule>}> */
    private array $memo = [];

    /** @var array<string, array<string, WorkspaceAllowance>> by workspace and metric */
    private array $allowances = [];

    /** @var array<string, ModulePause>|null by module; the same in every workspace */
    private ?array $pauses = null;

    public function __construct(private readonly WorkspaceContext $context, private readonly ModuleRegistry $modules) {}

    public function plan(): Plan
    {
        return $this->load()['plan'];
    }

    /** What the workspace may use of a metric: the limit of its plan and what was given on top. Null is no limit. */
    public function limit(string $metric): ?int
    {
        $limit = $this->plan()->limit($metric);

        return $limit === null ? null : $limit + (int) $this->allowance($metric)?->amount;
    }

    /** What a super-admin gave on top of the plan, while it runs. Never for a member's eyes. */
    public function allowance(string $metric): ?WorkspaceAllowance
    {
        $workspace = $this->context->requireWorkspace();
        $this->allowances[$workspace->workspaceId()] ??= WorkspaceAllowance::query()->get()->keyBy('metric')->all();
        $allowance = $this->allowances[$workspace->workspaceId()][$metric] ?? null;

        return $allowance?->isRunning($workspace->workspaceTimezone()) ? $allowance : null;
    }

    /** Core and platform modules are always on. Any other module is on when the plan has it, it fits the type of workspace, and the workspace switched it on. */
    public function enabled(string $moduleKey): bool
    {
        $manifest = $this->modules->find($moduleKey);
        if ($manifest === null) {
            return false;
        }

        return $manifest->alwaysOn() || ($this->unavailableBecause($manifest) === null && $this->switchedOn($moduleKey));
    }

    /** {@inheritDoc} A module that is always on cannot be paused. */
    public function pausedMessage(string $moduleKey): ?string
    {
        $pause = $this->pauses()[$moduleKey] ?? null;

        return $pause !== null && $this->enabled($moduleKey) && $this->modules->get($moduleKey)->alwaysOn() === false ? $pause->message() : null;
    }

    /** What the pauses say now, in the language of the request, as part of the key of a cached answer. */
    public function pausesFingerprint(): string
    {
        return (string) json_encode(array_map(fn (ModulePause $pause) => $pause->message(), $this->pauses()));
    }

    /** `plan` or `workspace_type` when this workspace cannot have the module at all, otherwise null. */
    public function unavailableBecause(Manifest $manifest): ?string
    {
        if ($manifest->alwaysOn()) {
            return null;
        }
        if (! $manifest->supports($this->context->requireWorkspace()->workspaceType())) {
            return self::REASON_TYPE;
        }

        return $this->plan()->includes($manifest->key) ? null : self::REASON_PLAN;
    }

    public function switchedOn(string $moduleKey): bool
    {
        return isset($this->load()['on'][$moduleKey]);
    }

    public function row(string $moduleKey): ?WorkspaceModule
    {
        return $this->load()['on'][$moduleKey] ?? null;
    }

    /** After the plan, a limit, a module or a pause changed. */
    public function forget(): void
    {
        $this->memo = [];
        $this->allowances = [];
        $this->pauses = null;
    }

    /** @return array<string, ModulePause> */
    private function pauses(): array
    {
        return $this->pauses ??= ModulePause::query()->orderBy('module_key')->get()->keyBy('module_key')->all();
    }

    /**
     * @return array{plan: Plan, on: array<string, WorkspaceModule>}
     */
    private function load(): array
    {
        $workspaceId = $this->context->requireId('Reading entitlements');

        return $this->memo[$workspaceId] ??= [
            // A workspace gets its plan when it is created; the default plan covers one that somehow has none.
            'plan' => WorkspaceSubscription::query()->where('status', WorkspaceSubscription::ACTIVE)->with('plan')->first()->plan ?? Plan::default(),
            'on' => WorkspaceModule::query()->where('enabled', true)->get()->keyBy('module_key')->all(),
        ];
    }
}
