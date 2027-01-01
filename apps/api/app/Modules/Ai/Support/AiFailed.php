<?php

namespace App\Modules\Ai\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use RuntimeException;
use Throwable;

/** The model did not answer, or not with something to use. Nothing happened: asking again is safe. */
final class AiFailed extends RuntimeException
{
    /** Not set up, not reachable, out of credit, too busy, or an answer that makes no sense. */
    public const string UNAVAILABLE = 'unavailable';

    /** It declined to answer this. */
    public const string REFUSED = 'refused';

    /** The question or the answer is longer than it can be. */
    public const string TOO_LONG = 'too_long';

    /** A super-admin switched Claude off, or it reached the limit of the month (AiBudget). Nothing was asked. */
    public const string PAUSED = 'paused';

    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message === '' ? $reason : $message, previous: $previous);
    }

    /** For an endpoint whose answer is the model's. */
    public function toApi(): ApiException
    {
        $code = 'ai_'.$this->reason;

        return ApiException::make(in_array($this->reason, [self::UNAVAILABLE, self::PAUSED], true) ? 503 : 422, $code, (string) __('ai::errors.'.$code));
    }
}
