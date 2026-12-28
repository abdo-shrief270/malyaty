<?php

namespace App\Modules\Admin\Support;

use App\Modules\Entitlements\Models\Plan;
use Illuminate\Database\Eloquent\Collection;

/**
 * The plans, read once per request. `plans` is a global table with a handful of rows, so a list of workspaces names
 * each one's plan from here instead of joining.
 */
final class PlanDirectory
{
    /** @var Collection<string, Plan>|null */
    private ?Collection $plans = null;

    /**
     * @return Collection<string, Plan> by id
     */
    public function all(): Collection
    {
        return $this->plans ??= Plan::query()->get()->keyBy('id');
    }

    /** The plan with this id. A workspace without a subscription is on the default plan, as the Entitlements module reads it. */
    public function find(?string $planId): ?Plan
    {
        return $this->all()->get((string) $planId) ?? $this->all()->first(fn (Plan $plan) => $plan->is_default);
    }

    /** After a plan was created, changed or deleted. */
    public function forget(): void
    {
        $this->plans = null;
    }
}
