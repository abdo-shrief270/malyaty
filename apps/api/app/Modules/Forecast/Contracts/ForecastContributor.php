<?php

namespace App\Modules\Forecast\Contracts;

use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;

/**
 * What a module expects to move, with its days (docs/01-architecture.md §10). A module names its class in the manifest (`forecast_contributor`).
 * The forecast, safe-to-spend, what-if and the calendar all ask it.
 *
 * It is asked only while the module is on and the acting member holds permission(). It reads through `visibleTo($window->userId)`, writes nothing, and
 * leaves out what another contributor has already: a transaction that waits is that of Transactions, whatever it belongs to.
 */
interface ForecastContributor
{
    /** The permission key without which a member learns nothing of it. */
    public function permission(): string;

    /**
     * Everything up to and with `$window->until`, also what is late: Movement::on() puts that on today.
     *
     * @return iterable<Movement>
     */
    public function movements(Window $window): iterable;
}
