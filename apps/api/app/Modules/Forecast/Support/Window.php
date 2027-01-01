<?php

namespace App\Modules\Forecast\Support;

/** For whom and for which time a ForecastContributor is asked, with the settings of the workspace. */
final readonly class Window
{
    /**
     * @param  string  $today  Y-m-d, the day it is in the workspace
     * @param  string  $until  Y-m-d, included
     * @param  list<string>  $accountIds  the accounts whose money counts, see Ahead
     * @param  bool  $cardInFull  whether a credit card is paid in full, or with the least it asks for
     */
    public function __construct(public string $userId, public string $today, public string $until, public array $accountIds, public bool $cardInFull, public bool $withGoals) {}
}
