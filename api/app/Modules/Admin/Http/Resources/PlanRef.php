<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Entitlements\Models\Plan;

/** The short form of a plan inside another resource. */
final class PlanRef
{
    /**
     * @return array{id: string, key: string, name: string}
     */
    public static function of(Plan $plan): array
    {
        return ['id' => $plan->id, 'key' => $plan->key, 'name' => $plan->name];
    }
}
