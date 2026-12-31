<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Admin\Support\PlanCatalog;
use App\Modules\Entitlements\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Plan
 */
final class AdminPlanResource extends JsonResource
{
    public function __construct(Plan $plan, private readonly int $workspaces)
    {
        parent::__construct($plan);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $all = in_array(Plan::ALL_MODULES, $this->modules, true);

        // Every metric of the catalog has an entry, so the form shows the same rows for every plan.
        $limits = [];
        foreach (app(PlanCatalog::class)->metricKeys() as $metric) {
            $limits[$metric] = $this->resource->limit($metric);
        }

        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            'is_default' => $this->is_default,
            'all_modules' => $all,
            'modules' => $all ? [] : $this->modules,
            'limits' => (object) $limits,
            'workspaces_count' => $this->workspaces,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
