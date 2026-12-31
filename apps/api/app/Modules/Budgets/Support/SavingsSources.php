<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\RatesOfDays;
use BcMath\Number;
use Closure;

/**
 * Money that people put aside without spending it. It counts as savings in the mode `percentage`. This module knows nobody who has
 * some, so the others register themselves in their `boot()`, and count while they are switched on:
 *
 *     $this->app->make(SavingsSources::class)->register('goals', fn (string $from, string $to): array => [[Money, '2027-01-05'], ...]);
 *
 * What it answers has to be the same for every member, without anything that is spent: an expense counts already.
 */
final class SavingsSources
{
    /** @var array<string, Closure(string, string): list<array{Money, string}>> */
    private array $sources = [];

    /**
     * @param  string  $module  the key of the module
     * @param  Closure(string, string): list<array{Money, string}>  $between  what was put aside from one day to another, both with them
     */
    public function register(string $module, Closure $between): void
    {
        $this->sources[$module] = $between;
    }

    /**
     * In the base currency, at the rate of the day of each.
     *
     * @return array{amount: Number, unconverted_currencies: list<string>}
     */
    public function in(string $month, string $currency): array
    {
        $gate = app(ModuleGate::class);
        $put = [];
        foreach ($this->sources as $module => $between) {
            if ($gate->enabled($module)) {
                $put = [...$put, ...$between(Month::first($month), Month::last($month))];
            }
        }

        $rates = app(RatesOfDays::class)->in($currency, array_map(fn (array $one): array => [$one[0]->currency, $one[1]], $put));
        $sum = new Number(0);
        $missing = [];
        foreach ($put as [$money, $day]) {
            $rate = $rates[$money->currency][$day] ?? null;
            if ($rate === null) {
                $missing[$money->currency] = true;
            } else {
                $sum += $rate->convert($money)->amount;
            }
        }
        ksort($missing);

        return ['amount' => $sum, 'unconverted_currencies' => array_keys($missing)];
    }
}
