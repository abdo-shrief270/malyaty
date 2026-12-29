<?php

namespace App\Modules\Kernel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * GET /ready: which version runs, and whether its database and cache answer. A release counts as live only when its public
 * address says so (infra/deploy/release.conf). /up only says that PHP runs.
 *
 * It names no reason: everybody can read this address, and the reason is in the log.
 */
final class ReadinessController
{
    public function __invoke(): JsonResponse
    {
        $database = $this->works(fn () => DB::selectOne('select 1 as one') !== null);
        // The store is asked for a key that nobody writes: an answer is enough.
        $cache = $this->works(function (): bool {
            Cache::get('kernel:ready');

            return true;
        });

        return new JsonResponse(
            ['version' => (string) config('app.release'), 'database' => $database, 'cache' => $cache],
            $database && $cache ? 200 : 503,
            ['Cache-Control' => 'no-store'],
        );
    }

    /** @param  callable(): bool  $check */
    private function works(callable $check): bool
    {
        try {
            return $check();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
