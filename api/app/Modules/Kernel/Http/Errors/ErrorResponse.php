<?php

namespace App\Modules\Kernel\Http\Errors;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns any exception into the one API error format. Registered for `api/*` requests by the Kernel provider.
 */
final class ErrorResponse
{
    private const array STATUS_CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        413 => 'payload_too_large',
        419 => 'csrf_token_mismatch',
        422 => 'unprocessable',
        429 => 'rate_limited',
        503 => 'service_unavailable',
    ];

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $headers
     */
    public static function make(int $status, string $code, string $message, array $details = [], array $headers = []): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details === [] ? new stdClass : $details,
            ],
        ], $status, $headers);
    }

    public static function from(Throwable $e, bool $debug = false): JsonResponse
    {
        if ($e instanceof ApiException) {
            return self::make($e->status, $e->errorCode, $e->getMessage(), $e->details, $e->headers);
        }

        if ($e instanceof ValidationException) {
            return self::make($e->status, 'validation_failed', ApiException::defaultMessage('validation_failed'), ['fields' => $e->errors()]);
        }

        if ($e instanceof AuthenticationException) {
            return self::make(401, 'unauthenticated', ApiException::defaultMessage('unauthenticated'));
        }

        if ($e instanceof AuthorizationException) {
            return self::make(403, 'forbidden', ApiException::defaultMessage('forbidden'));
        }

        if ($e instanceof ModelNotFoundException) {
            return self::make(404, 'not_found', ApiException::defaultMessage('not_found'));
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $code = self::STATUS_CODES[$status] ?? ($status >= 500 ? 'server_error' : 'bad_request');
            $headers = array_map(fn (mixed $value) => is_scalar($value) ? (string) $value : '', $e->getHeaders());
            $details = $e instanceof ThrottleRequestsException && isset($headers['Retry-After'])
                ? ['retry_after' => (int) $headers['Retry-After']]
                : [];

            return self::make($status, $code, ApiException::defaultMessage($code), $details, $headers);
        }

        return self::make(500, 'server_error', ApiException::defaultMessage('server_error'), $debug ? [
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile().':'.$e->getLine(),
        ] : []);
    }
}
