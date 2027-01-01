<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Name;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Notifications\Support\Said;
use App\Modules\Reports\Support\Sums;
use Carbon\CarbonImmutable;

/**
 * What is told about budgets: that spending reached a threshold. The subject is the alert and not the budget, because the alert knows
 * whom it is for (`for_user_id`).
 */
final class BudgetNotifications
{
    public const string THRESHOLD = 'budget.threshold';

    /**
     * @return NotificationType<BudgetAlert>
     */
    public static function threshold(): NotificationType
    {
        return new NotificationType(
            key: self::THRESHOLD,
            group: 'budgets',
            texts: 'budgets::notifications',
            subject: 'budget_alert',
            permission: 'budgets.view',
            load: fn (array $ids, User $user) => app(AlertReader::class)->read($ids, $user),
            say: self::say(...),
            isFor: self::isFor(...),
            module: 'budgets',
            order: 50,
        );
    }

    /** Not when it is not true any more as they see it, is long over, or they are told something that says it already. */
    private static function isFor(BudgetAlert $alert, string $on, string $today, User $user): bool
    {
        $reading = $alert->reading;
        $passed = $reading?->usage?->passed() ?? [];

        return $reading !== null && in_array($alert->threshold, $passed, true)
            && $reading->lastMonth() >= Month::plus(Month::of($today), -1)
            && ! $alert->isToldBetter($user, $passed);
    }

    private static function say(BudgetAlert $alert, string $on, string $day): Said
    {
        /** @var AlertReading $reading */
        $reading = $alert->reading;
        $isSaving = $reading->kind === AlertReading::SAVINGS;
        $isAll = $alert->threshold === 100;
        $group = in_array($reading->kind, [AlertReading::NEEDS, AlertReading::WANTS, AlertReading::SAVINGS], true);

        return new Said(
            __("budgets::notifications.{$reading->kind}.".($isAll ? 'all' : 'part'), ['name' => Name::in($reading->name), 'percent' => $alert->threshold]),
            $reading->name !== '' ? $reading->name : __("budgets::notifications.{$reading->kind}.name"),
            $group ? 'chart-pie' : 'gauge',
            $reading->days === null
                ? __('budgets::notifications.'.($isSaving ? 'saved' : 'spent'), ['month' => self::month($reading->month, $day)])
                : __('budgets::notifications.spent_days', ['from' => Days::date($reading->days[0], $day), 'to' => Days::date($reading->days[1], $day)]),
            $reading->usage === null ? null : app(Sums::class)->money((string) $reading->usage->spent),
            ['kind' => 'budget_month', 'id' => $reading->month],
            $alert->threshold >= 100 && ! $isSaving ? Said::ATTENTION : Said::NEUTRAL,
        );
    }

    /** "December", with the year when it is another one. */
    private static function month(string $month, string $day): string
    {
        return CarbonImmutable::parse(Month::first($month), 'UTC')->settings(['locale' => app()->getLocale()])
            ->isoFormat(substr($month, 0, 4) === substr($day, 0, 4) ? 'MMMM' : 'MMMM YYYY');
    }
}
