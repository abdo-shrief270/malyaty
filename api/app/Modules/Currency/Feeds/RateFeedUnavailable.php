<?php

namespace App\Modules\Currency\Feeds;

use RuntimeException;
use Throwable;

/** The source of the rates gave nothing usable. The rates that are stored stay as they are. */
final class RateFeedUnavailable extends RuntimeException
{
    /**
     * @param  int|null  $retryAfter  seconds the source asked us to wait
     */
    public function __construct(string $message, public readonly ?int $retryAfter = null, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
