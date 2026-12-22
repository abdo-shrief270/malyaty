<?php

namespace App\Modules\Kernel\Testing;

use App\Modules\Kernel\Contracts\ContractRepository;
use App\Modules\Kernel\Contracts\SchemaValidator;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * Behind `$response->assertContract()`: the response of the request just made must be one the OpenAPI
 * contract describes for that route and status, and its JSON must fit the contract's schema.
 */
final class ContractAssertions
{
    /**
     * @param  TestResponse<Response>  $response
     */
    public static function assertMatches(TestResponse $response): void
    {
        $request = $response->baseRequest;
        Assert::assertNotNull($request, 'assertContract() needs a response that came from a test request.');

        $route = $request->route();
        $uri = '/'.trim($route instanceof Route ? $route->uri() : $request->path(), '/');
        Assert::assertStringStartsWith('/api/v1/', $uri, 'assertContract() is for /api/v1 routes.');
        $path = substr($uri, strlen('/api/v1'));
        $label = $request->method().' '.$path;

        $contracts = app(ContractRepository::class);
        $operation = $contracts->operation($request->method(), $path);
        Assert::assertNotNull($operation, "{$label} is not in the contract.");

        $status = (string) $response->getStatusCode();
        $described = $operation['responses'][$status] ?? $operation['responses']['default'] ?? null;
        Assert::assertNotNull($described, "{$label} answered {$status}, which the contract does not describe.");
        if (isset($described['$ref'])) {
            $described = $contracts->resolve($described['$ref']);
            Assert::assertNotNull($described, "{$label}: the response reference for {$status} does not resolve.");
        }

        $schema = $described['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            Assert::assertSame('', (string) $response->getContent(), "{$label} answered {$status} with a body the contract does not describe.");

            return;
        }

        $body = json_decode((string) $response->getContent(), false, 64, JSON_THROW_ON_ERROR);
        $errors = (new SchemaValidator($contracts))->validate($body, $schema);

        Assert::assertSame([], $errors, "{$label} answered {$status} with a body that does not fit the contract:\n".implode("\n", $errors));
    }
}
