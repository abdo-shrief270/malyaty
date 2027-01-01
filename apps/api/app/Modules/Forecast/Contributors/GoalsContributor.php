<?php

namespace App\Modules\Forecast\Contributors;

use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;
use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What each goal with a day suggests to put aside, in the months that are left (`suggested_monthly` in goals.yaml). What is left of this month's part is wanted
 * now, that of the others on the 1st. What was put aside this month is taken off first, or a goal would ask for its part again right after it got it.
 */
final class GoalsContributor implements ForecastContributor
{
    public function permission(): string
    {
        return 'goals.view';
    }

    public function movements(Window $window): iterable
    {
        if (! $window->withGoals) {
            return;
        }
        $month = CarbonImmutable::parse($window->today, 'UTC')->startOfMonth();
        $goals = Goal::query()->withSaved()->where('status', Goal::ACTIVE)->whereNotNull('target_on')
            ->withSum(['contributions as saved_this_month' => fn (Builder $contributions) => $contributions->scopes('counting')->where('contributed_on', '>=', $month->toDateString())], 'amount')
            ->orderBy('id')->get();

        foreach ($goals as $goal) {
            $last = CarbonImmutable::parse((string) $goal->target_on, 'UTC');
            $months = max(($last->year - $month->year) * 12 + $last->month - $month->month, 0) + 1;
            $missing = $goal->target_amount - (int) $goal->saved;
            $already = (int) $goal->getAttribute('saved_this_month');
            for ($number = 0; $number < $months && $missing > 0; $number++) {
                $on = $number === 0 ? $window->today : $month->addMonths($number)->toDateString();
                if ($on > $window->until) {
                    break;
                }
                $part = min(max(intdiv($missing + $already + $months - $number - 1, $months - $number) - $already, 0), $missing);
                [$missing, $already] = [$missing - $part, 0];
                if ($part > 0) {
                    yield new Movement(plannedOn: $on, amount: Money::of(-$part, $goal->currency), group: Movement::GOALS, kind: 'goal', record: ['goal', $goal->id], title: $goal->name);
                }
            }
        }
    }
}
