<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\PlanCatalog;
use App\Modules\Admin\Support\PlanDirectory;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Entitlements\Support\WorkspaceEntitlements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates or changes a plan: its name, the modules it includes and its limit per metric (null = not limited).
 *
 * There is always exactly one default plan, the one a new workspace starts on. Making a plan the default takes the
 * flag from the plan that had it, in the same transaction; taking the flag off the default plan is refused, because
 * no plan would be left to start on. A plan's key never changes once it exists. Where the database enforces a rule
 * (one default, unique key) and two admins meet, the loser gets the same validation error the request would give.
 *
 * A change reaches the plan's workspaces at once: the capabilities are cached under the plan's module list, limits
 * are read on every request, and what this process remembered about the plan is forgotten here.
 */
final class SavePlan
{
    public function __construct(
        private readonly PlanCatalog $catalog,
        private readonly PlanDirectory $plans,
        private readonly WorkspaceEntitlements $entitlements,
        private readonly AdminAudit $audit,
    ) {}

    /**
     * On an existing plan only what is present in `$data` changes.
     *
     * @param  Plan|null  $plan  null creates one
     * @param  array{key?: string, name?: string, is_default?: bool, all_modules?: bool, modules?: list<string>, limits?: array<string, int|null>}  $data
     *
     * @throws ValidationException
     */
    public function handle(User $admin, ?Plan $plan, array $data): Plan
    {
        $creating = $plan === null;
        $plan ??= new Plan(['name' => '', 'is_default' => false, 'modules' => [], 'limits' => []]);
        foreach ($creating ? ['key', 'name'] : [] as $field) {
            if (trim((string) ($data[$field] ?? '')) === '') {
                throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => $field])]);
            }
        }

        $before = ['name' => $plan->name, 'is_default' => $plan->is_default, 'modules' => $plan->modules, 'limits' => $plan->limits];
        $after = [
            'name' => $data['name'] ?? $plan->name,
            'is_default' => $data['is_default'] ?? $plan->is_default,
            'modules' => $this->modules($plan, $data),
            'limits' => $this->limits($plan, $data, $creating),
        ];

        if (! $after['is_default'] && $before['is_default']) {
            throw ValidationException::withMessages(['is_default' => __('admin::validation.default_plan_required')]);
        }

        try {
            DB::transaction(function () use ($admin, $plan, $creating, $data, $before, $after): void {
                if ($after['is_default'] && ! $before['is_default']) {
                    Plan::query()->where('is_default', true)->update(['is_default' => false]);
                }
                if ($creating) {
                    $plan->key = (string) ($data['key'] ?? '');
                }
                $plan->fill($after)->save();

                $changes = [];
                foreach ($after as $attribute => $new) {
                    if ($creating) {
                        $changes[$attribute] = $new;
                    } elseif (! self::same($before[$attribute], $new)) {
                        $changes[$attribute] = ['old' => $before[$attribute], 'new' => $new];
                    }
                }
                if ($changes !== []) {
                    $this->audit->record($admin, $creating ? 'plan.created' : 'plan.updated', $plan, $changes);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages(str_contains($e->getMessage(), 'plans_default_unique')
                ? ['is_default' => __('admin::validation.default_plan_conflict')]
                : ['key' => __('admin::validation.plan_key_taken')]);
        }

        $this->plans->forget();
        $this->entitlements->forget();

        return $plan;
    }

    /**
     * Strict, because "not limited" (null) and a limit of zero are opposites. The order of keys and of modules says
     * nothing: PostgreSQL does not keep the first and the panel does not mean the second.
     */
    private static function same(mixed $before, mixed $after): bool
    {
        if (is_array($before) && is_array($after)) {
            array_is_list($before) ? sort($before) : ksort($before);
            array_is_list($after) ? sort($after) : ksort($after);
        }

        return $before === $after;
    }

    /**
     * `["*"]` for every module, otherwise the sorted list.
     *
     * @param  array{all_modules?: bool, modules?: list<string>}  $data
     * @return list<string>
     */
    private function modules(Plan $plan, array $data): array
    {
        $hadAll = in_array(Plan::ALL_MODULES, $plan->modules, true);
        // A list sent without the flag is a choice of modules; nothing sent leaves the plan as it is.
        $all = $data['all_modules'] ?? (isset($data['modules']) ? false : $hadAll);
        if ($all) {
            return [Plan::ALL_MODULES];
        }

        $modules = array_values(array_unique($data['modules'] ?? ($hadAll ? [] : $plan->modules)));
        sort($modules);

        return $modules;
    }

    /**
     * One entry per metric of the catalog; null means not limited. Sent limits replace them all.
     *
     * @param  array{limits?: array<string, int|null>}  $data
     * @return array<string, int|null>
     */
    private function limits(Plan $plan, array $data, bool $creating): array
    {
        if (! $creating && ! array_key_exists('limits', $data)) {
            return $plan->limits;
        }

        $limits = [];
        foreach ($this->catalog->metricKeys() as $metric) {
            $limit = $data['limits'][$metric] ?? null;
            $limits[$metric] = $limit === null ? null : (int) $limit;
        }

        return $limits;
    }
}
