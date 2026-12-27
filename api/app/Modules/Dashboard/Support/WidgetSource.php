<?php

namespace App\Modules\Dashboard\Support;

/**
 * Makes the data of one dashboard widget for the acting member. Registered in WidgetSources by the module that owns the
 * widget.
 *
 * It is asked only when the member has the widget: their role allows it and its module is on. It reads through
 * `visibleTo` like everything else, and it keeps nothing for the next member. Whatever it writes is rolled back.
 */
interface WidgetSource
{
    /** What `json_encode` turns into the data of the widget, as the contract of its module describes it. */
    public function data(): mixed;
}
