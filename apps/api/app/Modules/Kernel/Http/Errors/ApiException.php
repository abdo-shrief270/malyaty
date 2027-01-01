<?php

namespace App\Modules\Kernel\Http\Errors;

use RuntimeException;

/**
 * An error the API answers on purpose, in the one error format (docs/03-api.md):
 * `{ "error": { "code", "message", "details" } }`. Throw it from Actions, middleware and policies.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function make(int $status, string $code, ?string $message = null, array $details = []): self
    {
        return new self($status, $code, $message ?? self::defaultMessage($code), $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function forbidden(string $code = 'forbidden', ?string $message = null, array $details = []): self
    {
        return self::make(403, $code, $message, $details);
    }

    public static function notFound(?string $message = null): self
    {
        return self::make(404, 'not_found', $message);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function conflict(string $code, ?string $message = null, array $details = []): self
    {
        return self::make(409, $code, $message, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function unprocessable(string $code, ?string $message = null, array $details = []): self
    {
        return self::make(422, $code, $message, $details);
    }

    /** `429 quota_exceeded` with the metric and the date the counter resets (null for limits that never reset). */
    public static function quotaExceeded(string $metric, ?string $resetsOn): self
    {
        return self::make(429, 'quota_exceeded', null, ['metric' => $metric, 'resets_on' => $resetsOn]);
    }

    /** `503 module_paused` with what people read (ModuleGate::pausedMessage()). */
    public static function modulePaused(string $module, string $message): self
    {
        return self::make(503, 'module_paused', $message, ['module' => $module, 'message' => $message]);
    }

    /** The translated message for a code, from the calling module's or the kernel's `errors` file. */
    public static function defaultMessage(string $code): string
    {
        $key = "kernel::errors.{$code}";
        $message = __($key);

        return is_string($message) && $message !== $key ? $message : (string) __('kernel::errors.server_error');
    }
}
