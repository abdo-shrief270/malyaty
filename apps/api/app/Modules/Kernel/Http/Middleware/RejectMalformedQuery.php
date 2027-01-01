<?php

namespace App\Modules\Kernel\Http\Middleware;

use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On every API route: a query string that is not valid UTF-8, or has a NUL byte in it, is answered with
 * `422 validation_failed` on the parameter. PostgreSQL refuses such text, so a list filter would otherwise end in a
 * server error in every module. In a body the rules of each field say it (Support\TypedText).
 */
final class RejectMalformedQuery
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $fields = self::malformed($request->query->all());
        if ($fields !== []) {
            throw ApiException::unprocessable('validation_failed', details: [
                'fields' => array_fill_keys($fields, [__('kernel::validation.encoding')]),
            ]);
        }

        return $next($request);
    }

    /**
     * The names of the parameters with malformed text, such as `filter.action`.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function malformed(array $values, string $prefix = ''): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            // The name goes into the answer, which is JSON and has to be valid itself.
            $name = $prefix.mb_scrub((string) $key, 'UTF-8');
            if (! self::valid((string) $key) || (is_string($value) && ! self::valid($value))) {
                $fields[] = $name;
            } elseif (is_array($value)) {
                array_push($fields, ...self::malformed($value, $name.'.'));
            }
        }

        return $fields;
    }

    private static function valid(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0");
    }
}
