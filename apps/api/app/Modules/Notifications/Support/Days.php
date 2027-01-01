<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Days and hours of the bound workspace, and how a text says them. */
final class Days
{
    public static function today(): string
    {
        return self::now()->toDateString();
    }

    /** The day it was in the workspace at a moment. */
    public static function of(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone(self::timezone())->toDateString();
    }

    public static function plus(string $day, int $days): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDays($days)->toDateString();
    }

    /** The moment an hour of a day begins in the workspace. */
    public static function at(string $day, int $hour): CarbonImmutable
    {
        return CarbonImmutable::parse($day, self::timezone())->setTime($hour, 0);
    }

    /** Now, or the next morning when it is night in the workspace: nobody is woken up. */
    public static function nextMoment(): CarbonImmutable
    {
        $now = self::now();

        return match (true) {
            $now->hour < (int) config('notifications.from_hour') => self::at($now->toDateString(), (int) config('notifications.from_hour')),
            $now->hour >= (int) config('notifications.to_hour') => self::at($now->addDay()->toDateString(), (int) config('notifications.from_hour')),
            default => $now,
        };
    }

    /** "today", "tomorrow", "in 3 days", "yesterday" or "3 days ago", seen from another day. */
    public static function say(string $on, string $from): string
    {
        $days = (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($on, 'UTC'));

        return $days < 0 ? trans_choice('notifications::days.ago', -$days) : trans_choice('notifications::days.in', $days);
    }

    /** "January 5" or "5 يناير", with the year when it is another one. Latin digits in both. */
    public static function date(string $on, string $from): string
    {
        $arabic = app()->getLocale() === 'ar';
        $year = substr($on, 0, 4) === substr($from, 0, 4) ? '' : ($arabic ? ' YYYY' : ', YYYY');

        return CarbonImmutable::parse($on, 'UTC')->settings(['locale' => app()->getLocale()])->isoFormat(($arabic ? 'D MMMM' : 'MMMM D').$year);
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    private static function timezone(): string
    {
        return app(WorkspaceContext::class)->requireWorkspace()->workspaceTimezone();
    }
}
