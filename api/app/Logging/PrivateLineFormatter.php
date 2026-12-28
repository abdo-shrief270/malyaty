<?php

namespace App\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

/**
 * One log entry per line, without what people recorded. PostgreSQL explains some errors with the values of the row
 * ("DETAIL: Failing row contains (...)", "Key (email)=(...) already exists"), and that text would end up in the logs
 * of the server. The other half, the bindings Laravel writes into the message, is off in config/database.php.
 */
final class PrivateLineFormatter extends LineFormatter
{
    public function __construct()
    {
        parent::__construct(null, 'Y-m-d H:i:s', true, true, true);
    }

    public function format(LogRecord $record): string
    {
        // Up to the next part of the message: a hint, the context, or what Laravel adds. A value can hold line breaks.
        return (string) preg_replace('/(DETAIL:\s+).*?(?=\s(?:HINT|CONTEXT|QUERY|SCHEMA NAME):|\s?\(Connection: |\) at \/|$)/s', '$1[removed]', parent::format($record));
    }
}
