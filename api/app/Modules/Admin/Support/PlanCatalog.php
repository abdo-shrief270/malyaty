<?php

namespace App\Modules\Admin\Support;

use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Support\Metrics;
use App\Modules\Kernel\Modules\Manifest;
use App\Modules\Kernel\Modules\ModuleRegistry;

/**
 * What a plan can be made of: the metrics it can limit and the modules it can include. The plan form of the panel
 * is built from this, and the plan requests are validated against it.
 */
final class PlanCatalog
{
    /**
     * The metrics of docs/04-modules-and-onboarding.md §7. The Entitlements module counts them and knows how each
     * resets, but has no public list of their names, so they are named here.
     */
    public const array METRICS = ['ai_credits', 'storage_bytes', 'webhook_events', 'api_requests', 'members'];

    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly Metrics $metrics,
        private readonly PlanDirectory $plans,
    ) {}

    /**
     * Every metric a plan can limit: the known ones, and any other a plan already carries.
     *
     * @return list<string>
     */
    public function metricKeys(): array
    {
        $carried = $this->plans->all()->flatMap(fn (Plan $plan) => array_keys($plan->limits))->all();

        return $this->metrics->sorted(array_values(array_unique([...self::METRICS, ...array_map(strval(...), $carried)])));
    }

    /**
     * @return list<array{key: string, period: string}>
     */
    public function metrics(): array
    {
        return array_map(fn (string $metric): array => ['key' => $metric, 'period' => $this->metrics->kind($metric)], $this->metricKeys());
    }

    /**
     * The modules a plan can list: feature modules that can be switched off. Core modules are in every plan.
     *
     * @return list<string>
     */
    public function switchableModules(): array
    {
        return array_keys(array_filter($this->modules->features(), fn (Manifest $manifest) => ! $manifest->alwaysOn()));
    }

    /**
     * @return list<array{key: string, core: bool, requires: list<string>, workspace_types: list<string>}>
     */
    public function modules(): array
    {
        return array_values(array_map(fn (Manifest $manifest): array => [
            'key' => $manifest->key,
            'core' => $manifest->alwaysOn(),
            'requires' => $manifest->requires,
            'workspace_types' => $manifest->workspaceTypes,
        ], $this->modules->features()));
    }
}
