<?php

namespace App\Modules\Kernel\Queue;

/**
 * For a queued job or notification that does nothing, or harm, when a super-admin runs it again long after it failed: a code
 * that expired, a person who was told already that it did not work. The system page (Operations) then does not offer it.
 * What is only sometimes unwanted looks at that itself when it runs, such as an email in `shouldSend()`.
 */
interface GoesStale
{
    /** Minutes from when it was first queued in which it can be run again. 0: never. */
    public static function freshFor(): int;
}
