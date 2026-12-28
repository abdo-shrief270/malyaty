<?php

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Entitlements\Unlimited;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Modules\ModuleLoader;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

beforeEach(function () {
    $registry = ModuleRegistry::discover(__DIR__.'/Fixtures/Modules', 'App\\Modules\\Kernel\\Tests\\Fixtures\\Modules');
    app(ModuleLoader::class)->load($registry->get('kernel_notes'));
    // The Kernel on its own: every module counts as on, as it does before Entitlements binds its gate.
    app()->bind(ModuleGate::class, Unlimited::class);
});

it('answers every API error as { error: { code, message, details } }', function (string $uri, int $status, string $code) {
    $this->getJson($uri)->assertApiError($status, $code)->assertJsonCount(1)->assertJsonCount(3, 'error');
})->with([
    'an error thrown on purpose' => ['/api/v1/kernel-errors/api', 429, 'quota_exceeded'],
    'no session or token' => ['/api/v1/kernel-errors/auth', 401, 'unauthenticated'],
    'a refused policy' => ['/api/v1/kernel-errors/authorization', 403, 'forbidden'],
    'an unknown route' => ['/api/v1/nothing-here', 404, 'not_found'],
    'an unexpected exception' => ['/api/v1/kernel-errors/crash', 500, 'server_error'],
]);

it('answers 401 to a request that does not say it accepts JSON', function () {
    $this->get('/api/v1/kernel-errors/auth')->assertApiError(401, 'unauthenticated');
});

it('carries the details of the error code', function () {
    $this->getJson('/api/v1/kernel-errors/api')
        ->assertJsonPath('error.details', ['metric' => 'ai_credits', 'resets_on' => '2027-01-01']);
});

it('answers a wrong method and a missing row in the same format', function () {
    TenantFixtureTable::create();
    app(WorkspaceContext::class)->bindId(strtolower((string) Str::ulid()));

    $this->deleteJson('/api/v1/kernel-notes')->assertApiError(405, 'method_not_allowed');
    $this->getJson('/api/v1/kernel-notes/'.strtolower((string) Str::ulid()))->assertApiError(404, 'not_found');
});

it('answers validation as 422 with the messages per field', function () {
    TenantFixtureTable::create();
    app(WorkspaceContext::class)->bindId(strtolower((string) Str::ulid()));

    $this->postJson('/api/v1/kernel-notes', ['price' => ['amount' => 12.5, 'currency' => 'EGP']], ['Accept-Language' => 'en'])
        ->assertValidationFailed(['title', 'price'])
        ->assertJsonPath('error.details.fields.price.0', 'The price must be an amount in minor units with a currency code.');
});

it('never leaks the internals of a crash when debug is off', function () {
    config(['app.debug' => false]);

    $response = $this->getJson('/api/v1/kernel-errors/crash')->assertApiError(500, 'server_error');

    expect($response->getContent())->not->toContain('secret detail')
        ->and($response->json('error.details'))->toBe([]);
});

it('translates error messages to the request language', function () {
    config(['kernel.default_locale' => 'ar']);
    $this->getJson('/api/v1/nothing-here', ['Accept-Language' => 'fr'])->assertJsonPath('error.message', 'لم نعثر على ما طلبته.');
    $this->getJson('/api/v1/nothing-here', ['Accept-Language' => 'en'])->assertJsonPath('error.message', 'We could not find what you asked for.');
    $this->getJson('/api/v1/nothing-here', ['Accept-Language' => 'ar'])->assertJsonPath('error.message', 'لم نعثر على ما طلبته.');
});

it('leaves pages outside the API alone', function () {
    $this->get('/nothing-here')->assertNotFound()->assertHeader('content-type', 'text/html; charset=utf-8');
});

it('refuses a query string that is not valid text, whatever the route, and names the parameter', function () {
    Route::middleware('api')->get('api/v1/kernel-echo', fn () => ['data' => request()->query('search')]);

    $this->getJson('/api/v1/kernel-echo?search='.urlencode('مصروف'))->assertOk()->assertJsonPath('data', 'مصروف');
    $refused = $this->getJson('/api/v1/kernel-echo?search=ok&filter[deep][name]=%FF&bad%FFname=1')->assertStatus(422)->assertApiError(422, 'validation_failed');
    expect(array_keys($refused->json('error.details.fields')))->toBe(['filter.deep.name', 'bad?name'])
        ->and($refused->json('error.details.fields')['filter.deep.name'])->toBe([__('kernel::validation.encoding')]);
});

it('refuses a JSON body that is no object and no list, whatever the route', function (string $body) {
    Route::middleware('api')->match(['POST', 'PATCH', 'DELETE'], 'api/v1/kernel-echo', fn () => ['data' => request()->all()]);

    foreach (['POST', 'PATCH', 'DELETE'] as $method) {
        foreach (['application/json', 'application/vnd.api+json; charset=utf-8'] as $type) {
            $refused = $this->call($method, '/api/v1/kernel-echo', server: ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], content: $body)->assertValidationFailed(['body']);
            expect($refused->json('error.details.fields.body'))->toBe([__('kernel::validation.body')]);
        }
    }
})->with(['a string' => ['"abc"'], 'a number' => ['5'], 'null' => ['null'], 'a boolean' => ['true'], 'half an object' => ['{'], 'no UTF-8' => ["{\"a\":\"\xff\"}"], 'half a character' => ['{"a":"\ud800"}'], 'a form' => ['a=1']]);

it('takes a body that is an object, a list, empty or no JSON at all', function (string $type, string $body, array $parameters, array $data) {
    Route::middleware('api')->post('api/v1/kernel-echo', fn () => ['data' => request()->all(), 'raw' => request()->getContent()]);

    $this->call('POST', '/api/v1/kernel-echo', $parameters, server: ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], content: $body)
        ->assertOk()->assertExactJson(['data' => $data, 'raw' => $body]);
})->with([
    'an object' => ['application/json', '{"a":1}', [], ['a' => 1]],
    'a list' => ['application/json', '[1]', [], [1]],
    'an empty object' => ['application/json', '{}', [], []],
    'nothing' => ['application/json', '', [], []],
    'white space' => ['application/json', " \n", [], []],
    'a form' => ['multipart/form-data', '', ['a' => '1'], ['a' => '1']],
    'something a receiver reads itself' => ['text/plain', 'x=5', [], []],
]);

it('keeps refusals out of the error log, and faults in it', function () {
    Exceptions::fake();

    app(ExceptionHandler::class)->report(ApiException::forbidden());
    Exceptions::assertNothingReported();

    app(ExceptionHandler::class)->report(ApiException::make(503, 'server_error'));
    Exceptions::assertReported(ApiException::class);
});
