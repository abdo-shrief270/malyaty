<?php

use App\Modules\Kernel\Contracts\ContractChecker;
use App\Modules\Kernel\Contracts\ContractException;
use App\Modules\Kernel\Contracts\ContractRepository;
use App\Modules\Kernel\Contracts\SchemaValidator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;

function contractsIn(array $files): ContractRepository
{
    $directory = sys_get_temp_dir().'/contracts-'.bin2hex(random_bytes(6)).'/openapi';
    (new Filesystem)->ensureDirectoryExists($directory);
    foreach ($files as $name => $content) {
        (new Filesystem)->ensureDirectoryExists(dirname($directory.'/'.$name));
        file_put_contents($directory.'/'.$name, $content);
    }

    return new ContractRepository($directory);
}

const NOTES_CONTRACT = <<<'YAML'
openapi: 3.1.0
info: { title: Notes, version: 1.0.0 }
paths:
  /notes:
    get:
      operationId: listNotes
      responses:
        "200":
          description: ok
          content:
            application/json:
              schema:
                type: object
                required: [data]
                properties:
                  data: { type: array, items: { $ref: "#/components/schemas/Note" } }
  /notes/{id}:
    get:
      operationId: showNote
      responses:
        "200": { description: ok }
components:
  schemas:
    Note:
      type: object
      required: [id, title, price]
      additionalProperties: false
      properties:
        id: { type: string }
        title: { type: [string, "null"] }
        price: { $ref: "#/components/schemas/Price" }
        kind: { enum: [a, b] }
    Price:
      type: object
      required: [amount]
      properties:
        amount: { type: integer }
YAML;

it('keeps the real contract and the real routes in step', function () {
    expect(app(ContractChecker::class)->problems())->toBe([]);

    $this->artisan('contracts:check')->assertSuccessful();
});

it('merges the module files into one document with the shared components', function () {
    $document = app(ContractRepository::class)->merged();

    expect($document['openapi'])->toBe('3.1.0')
        ->and($document['servers'])->toBe([['url' => '/api/v1']])
        ->and($document['components']['schemas'])->toHaveKeys(['Error', 'Money', 'PageMeta'])
        ->and($document['components']['parameters'])->toHaveKeys(['WorkspaceId', 'IdempotencyKey', 'Cursor', 'Limit']);
});

it('writes the merged document with contracts:merge', function () {
    $output = sys_get_temp_dir().'/merged-'.bin2hex(random_bytes(6)).'.json';

    $this->artisan('contracts:merge', ['--output' => $output])->assertSuccessful();

    expect(json_decode(file_get_contents($output), true)['openapi'])->toBe('3.1.0');
});

it('reports a route without a contract entry and a contract entry without a route', function () {
    Route::prefix('api/v1')->get('/undocumented/{thing}', fn () => 'x');
    Route::prefix('api/v1')->get('/notes/{note}', fn () => 'x');
    $checker = new ContractChecker(contractsIn(['notes.yaml' => NOTES_CONTRACT]), app('router'));

    // The real modules' routes are reported too, since this contract holds only the notes.
    expect($checker->problems())
        ->toContain('GET /undocumented/{} is a route without a contract entry.')
        ->toContain('GET /notes is in the contract but has no route.')
        ->not->toContain('GET /notes/{} is a route without a contract entry.')
        ->not->toContain('GET /notes/{} is in the contract but has no route.');
});

it('refuses two files that define the same operation or component', function () {
    $contracts = contractsIn(['a.yaml' => NOTES_CONTRACT, 'b.yaml' => str_replace('type: integer', 'type: string', NOTES_CONTRACT)]);

    expect(fn () => $contracts->merged())->toThrow(ContractException::class, 'already defined in a.yaml');
});

it('reports broken references, missing operation ids and missing responses', function () {
    $broken = str_replace(['operationId: showNote', '#/components/schemas/Price'], ['operationId: listNotes', '#/components/schemas/Missing'], NOTES_CONTRACT);

    expect(contractsIn(['notes.yaml' => $broken])->problems())->toBe([
        'GET /notes/{id} reuses the operationId [listNotes] of GET /notes.',
        '#/components/schemas/Note/properties/price points at [#/components/schemas/Missing], which does not exist.',
    ]);
});

it('pulls a schema file in as a component', function () {
    $contracts = contractsIn([
        'caps.yaml' => "openapi: 3.1.0\ninfo: { title: C, version: 1.0.0 }\npaths:\n  /caps:\n    get:\n      operationId: caps\n      responses:\n        \"200\":\n          description: ok\n          content: { application/json: { schema: { \$ref: \"../schemas/capabilities.schema.json\" } } }\n",
        '../schemas/capabilities.schema.json' => '{"$schema":"https://json-schema.org/draft/2020-12/schema","type":"object","required":["role"]}',
    ]);

    expect($contracts->problems())->toBe([])
        ->and($contracts->merged()['components']['schemas']['Capabilities'])->toBe(['type' => 'object', 'required' => ['role']])
        ->and($contracts->operation('GET', '/caps')['responses']['200']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/Capabilities']);
});

it('validates a JSON value against a contract schema', function (string $json, array $errors) {
    $contracts = contractsIn(['notes.yaml' => NOTES_CONTRACT]);
    $schema = $contracts->operation('GET', '/notes')['responses']['200']['content']['application/json']['schema'];

    expect((new SchemaValidator($contracts))->validate(json_decode($json), $schema))->toBe($errors);
})->with([
    'a fitting body' => ['{"data":[{"id":"1","title":null,"price":{"amount":5},"kind":"a"}]}', []],
    'an empty list' => ['{"data":[]}', []],
    'a missing property' => ['{"data":[{"id":"1","title":"t"}]}', ['$.data[0]: missing `price`']],
    'a wrong type behind a reference' => ['{"data":[{"id":"1","title":"t","price":{"amount":"5"}}]}', ['$.data[0].price.amount: expected integer, got string']],
    'a float where an integer belongs' => ['{"data":[{"id":"1","title":"t","price":{"amount":5.5}}]}', ['$.data[0].price.amount: expected integer, got double']],
    'a property outside the contract' => ['{"data":[{"id":"1","title":"t","price":{"amount":5},"secret":1}]}', ['$.data[0]: `secret` is not in the contract']],
    'a value outside the enum' => ['{"data":[{"id":"1","title":"t","price":{"amount":5},"kind":"c"}]}', ['$.data[0].kind: "c" is not one of ["a","b"]']],
    'an object where a list belongs' => ['{"data":{}}', ['$.data: expected array, got object']],
]);

it('checks formats, patterns and bounds', function (mixed $value, array $schema, bool $fits) {
    $errors = (new SchemaValidator(contractsIn(['notes.yaml' => NOTES_CONTRACT])))->validate($value, $schema);

    expect($errors === [])->toBe($fits);
})->with([
    'a timestamp' => ['2027-01-15T10:00:00.000000Z', ['type' => 'string', 'format' => 'date-time'], true],
    'a timestamp with an offset' => ['2027-01-15T10:00:00+02:00', ['type' => 'string', 'format' => 'date-time'], true],
    'words where a timestamp belongs' => ['yesterday', ['type' => 'string', 'format' => 'date-time'], false],
    'a date where a timestamp belongs' => ['2027-01-15', ['type' => 'string', 'format' => 'date-time'], false],
    'a date' => ['2027-02-28', ['type' => 'string', 'format' => 'date'], true],
    'a day that does not exist' => ['2027-02-30', ['type' => 'string', 'format' => 'date'], false],
    'null where a date may be null' => [null, ['type' => ['string', 'null'], 'format' => 'date'], true],
    'an email' => ['mona@example.com', ['type' => 'string', 'format' => 'email'], true],
    'not an email' => ['mona', ['type' => 'string', 'format' => 'email'], false],
    'a format it does not know' => ['anything', ['type' => 'string', 'format' => 'ulid'], true],
    'a matching pattern' => ['EGP', ['type' => 'string', 'pattern' => '^[A-Z]{3}$'], true],
    'a pattern that does not match' => ['egp', ['type' => 'string', 'pattern' => '^[A-Z]{3}$'], false],
    'too long' => ['abcd', ['type' => 'string', 'maxLength' => 3], false],
    'too short' => ['', ['type' => 'string', 'minLength' => 1], false],
    'below the minimum' => [-1, ['type' => 'integer', 'minimum' => 0], false],
    'above the maximum' => [101, ['type' => 'integer', 'maximum' => 100], false],
    'inside the bounds' => [100, ['type' => 'integer', 'minimum' => 0, 'maximum' => 100], true],
]);
