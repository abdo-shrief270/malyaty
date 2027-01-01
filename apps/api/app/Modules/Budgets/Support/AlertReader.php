<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Support\Days;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Collection;

/** Reads alerts for the acting member: only theirs and those for everybody, by the names and the numbers they see now. */
final class AlertReader
{
    public function __construct(private readonly MonthStatus $status, private readonly WorkspaceContext $context, private readonly ModuleGate $modules) {}

    /**
     * Without those that are about nothing the member may see. Fills `reading`.
     *
     * @param  list<string>  $ids
     * @return Collection<int, BudgetAlert>
     */
    public function read(array $ids, User $user): Collection
    {
        $alerts = BudgetAlert::query()->visibleTo($user)->whereKey($ids)->get();
        if ($alerts->isEmpty()) {
            return $alerts;
        }
        $budgets = Budget::query()->ofScopes()->whereKey($alerts->where('subject_type', BudgetAlert::BUDGET)->pluck('subject_key'))->with(Budget::SHOWN)->get()->keyBy('id');
        $projects = $this->projects($budgets);
        $categories = ExpenseCategories::read();

        $usages = [];
        foreach ($alerts as $alert) {
            $budget = $alert->subject_type === BudgetAlert::BUDGET ? $budgets->get($alert->subject_key) : null;
            [$kind, $name] = match (true) {
                $alert->subject_type === BudgetAlert::GROUP => [$alert->subject_key, ''],
                $alert->subject_type === BudgetAlert::ENVELOPE => [AlertReading::ENVELOPE, $categories->data($alert->subject_key)['name'] ?? null],
                $budget?->scope_type === Budget::CATEGORY => [AlertReading::LIMIT, $budget->category?->name],
                $budget?->scope_type === Budget::PROJECT => [AlertReading::LIMIT, $projects[(string) $budget->scope_id] ?? null],
                // Their module does not exist yet, so nobody can say which one it is.
                $budget?->scope_type === Budget::COST_CENTER => [AlertReading::COST_CENTER, ''],
                default => [null, null],
            };
            if ($kind === null || $name === null) {
                continue;
            }
            $days = $alert->month_on === null && $budget !== null ? [$budget->starts_on, (string) $budget->ends_on] : null;
            // All that is spent in its days, so as it stands in the last month of them. Each month is counted once.
            $counted = Month::of($days[1] ?? (string) $alert->month_on);
            $usages[$counted] ??= $this->status->usages($counted);
            // The page shows a total in every month it runs in: the one in which it was raised.
            $month = $days === null ? $counted : max(Month::of($days[0]), min($counted, Month::of(Days::of($alert->created_at))));
            $alert->reading = new AlertReading($kind, $name, $month, $days, $usages[$counted][$alert->subject_type][$alert->subject_key] ?? null);
        }

        return $alerts->filter(fn (BudgetAlert $alert): bool => $alert->reading !== null)->values();
    }

    /**
     * The names of the projects the member may see. Projects is not in `requires`: see README.md.
     *
     * @param  Collection<array-key, Budget>  $budgets
     * @return array<string, string>
     */
    private function projects(Collection $budgets): array
    {
        $ids = $budgets->where('scope_type', Budget::PROJECT)->pluck('scope_id')->all();

        return $ids !== [] && $this->context->can('projects.view') && $this->modules->enabled('projects')
            ? Project::query()->whereKey($ids)->pluck('name', 'id')->all() : [];
    }
}
