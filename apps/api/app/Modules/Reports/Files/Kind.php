<?php

namespace App\Modules\Reports\Files;

/** What the cells of a column hold. An empty cell of any kind is null. */
enum Kind
{
    /** A string, typed by somebody or not: nothing of it is ever run. */
    case Text;
    /** Money in the base currency of the workspace, which the name of the column says. */
    case Money;
    /** Hundredths of a percent. */
    case Share;
    /** A day (Y-m-d), of which only the month counts. */
    case Month;
    /** A day (Y-m-d). */
    case Day;
}
