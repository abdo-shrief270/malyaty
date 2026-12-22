<?php

namespace App\Modules\Kernel\Http\Middleware;

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Idempotency\IdempotencyKey;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Idempotency-Key` on POST routes that create money movement (docs/03-api.md). Route middleware `idempotent`.
 *
 * The first request with a key runs and its successful response is kept for a day. The same key with the same
 * body answers with that response again (`Idempotency-Replayed: true`) and creates nothing. The same key with
 * another body is refused, and so is a second request while the first is still running. Without the header the
 * request runs as usual.
 */
final class Idempotent
{
    public function __construct(private readonly WorkspaceContext $workspace) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null || ! $request->isMethod('POST')) {
            return $next($request);
        }
        if ($key === '' || strlen($key) > 255) {
            throw ApiException::unprocessable('validation_failed', details: [
                'fields' => ['Idempotency-Key' => [__('kernel::validation.idempotency_key')]],
            ]);
        }

        $scope = hash('sha256', implode('|', [
            (string) ($request->user()?->getAuthIdentifier() ?? 'guest'),
            (string) $this->workspace->id(),
            $request->path(),
            $key,
        ]));
        $requestHash = hash('sha256', $request->getContent().'|'.http_build_query($request->query()));

        $claimed = IdempotencyKey::query()->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'scope' => $scope,
            'request_hash' => $requestHash,
            'created_at' => now(),
        ]) === 1;

        if (! $claimed) {
            return $this->replay($scope, $requestHash);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            IdempotencyKey::query()->where('scope', $scope)->delete();

            throw $e;
        }

        if ($response->isSuccessful()) {
            IdempotencyKey::query()->where('scope', $scope)->update([
                'response_status' => $response->getStatusCode(),
                'response_body' => (string) $response->getContent(),
            ]);
        } else {
            // A refused or failed request created nothing, so the client may send the key again.
            IdempotencyKey::query()->where('scope', $scope)->delete();
        }

        return $response;
    }

    private function replay(string $scope, string $requestHash): Response
    {
        $stored = IdempotencyKey::query()->where('scope', $scope)->first();

        if ($stored === null || $stored->response_status === null) {
            throw ApiException::conflict('idempotency_in_progress');
        }
        if (! hash_equals($stored->request_hash, $requestHash)) {
            throw ApiException::unprocessable('idempotency_key_reused');
        }

        return JsonResponse::fromJsonString((string) $stored->response_body, $stored->response_status, ['Idempotency-Replayed' => 'true']);
    }
}
