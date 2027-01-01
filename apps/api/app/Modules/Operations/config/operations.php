<?php

// Merged by OperationsServiceProvider, and part of the cached configuration like the files in /config.
$mails = env('MAIL_DAILY_LIMIT', 100); // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig

return [
    // How many emails the mail service takes in a day (UTC): 100 on its free plan. Empty when there is no limit.
    'mail_daily_limit' => in_array($mails, [null, ''], true) ? null : (int) $mails,
];
