<?php

namespace App\Modules\Kernel\Testing;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assertions every module's API tests share, as methods on the test response:
 *
 *     $response->assertApiError(403, 'workspace_forbidden');
 *     $response->assertValidationFailed(['email', 'password']);
 *     $response->assertContract();
 */
final class ApiAssertions
{
    public static function register(): void
    {
        TestResponse::macro('assertApiError', function (int $status, string $code): TestResponse {
            /** @var TestResponse<Response> $this */
            $this->assertStatus($status)->assertJsonStructure(['error' => ['code', 'message', 'details']]);
            Assert::assertSame($code, $this->json('error.code'));
            Assert::assertIsString($this->json('error.message'));
            Assert::assertNotSame('', $this->json('error.message'));

            return $this;
        });

        TestResponse::macro('assertValidationFailed', function (array $fields): TestResponse {
            /** @var TestResponse<Response> $this */
            $this->assertStatus(422);
            Assert::assertSame('validation_failed', $this->json('error.code'));
            foreach ($fields as $field) {
                Assert::assertArrayHasKey($field, (array) $this->json('error.details.fields'), "Expected a validation error on [{$field}].");
            }

            return $this;
        });

        TestResponse::macro('assertContract', function (): TestResponse {
            /** @var TestResponse<Response> $this */
            ContractAssertions::assertMatches($this);

            return $this;
        });
    }
}
