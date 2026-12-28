<?php

namespace App\Modules\Kernel\Http\Middleware;

use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On every API route: a body that is sent as JSON has to be an object or a list, else it is answered with
 * `422 validation_failed`. Laravel reads anything else as "no fields", and an endpoint whose fields are all optional
 * would do its work without what the client meant to say. An empty body and other content types pass as they are.
 */
final class RejectMalformedBody
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isJson()) {
            $body = (string) $request->getContent();
            if (trim($body) !== '' && ! is_array(json_decode($body, true))) {
                throw ApiException::unprocessable('validation_failed', details: ['fields' => ['body' => [__('kernel::validation.body')]]]);
            }
        }

        return $next($request);
    }
}
