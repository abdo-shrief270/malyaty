<?php

use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Entitlements\Unlimited;
use App\Modules\Kernel\Idempotency\IdempotencyKey;
use App\Modules\Kernel\Modules\ModuleLoader;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Models\Note;
use Illuminate\Support\Str;

beforeEach(function () {
    $registry = ModuleRegistry::discover(__DIR__.'/Fixtures/Modules', 'App\\Modules\\Kernel\\Tests\\Fixtures\\Modules');
    app(ModuleLoader::class)->load($registry->get('kernel_notes'));
    // The Kernel on its own: every module counts as on, as it does before Entitlements binds its gate.
    app()->bind(ModuleGate::class, Unlimited::class);
    TenantFixtureTable::create();
    app(WorkspaceContext::class)->bindId(strtolower((string) Str::ulid()));
});

describe('cursor pagination', function () {
    beforeEach(function () {
        foreach (range(1, 30) as $number) {
            Note::query()->create(['id' => sprintf('01hz0000000000000000000%03d', $number), 'title' => "Note {$number}"]);
        }
    });

    it('returns 25 rows by default, newest first, with a cursor for the next page', function () {
        $first = $this->getJson('/api/v1/kernel-notes')->assertOk()->assertJsonStructure(['data', 'meta' => ['next_cursor']]);

        expect($first->json('data'))->toHaveCount(25)
            ->and($first->json('data.0.title'))->toBe('Note 30')
            ->and($first->json('meta.next_cursor'))->toBeString();

        $second = $this->getJson('/api/v1/kernel-notes?cursor='.$first->json('meta.next_cursor'))->assertOk();

        expect($second->json('data'))->toHaveCount(5)
            ->and($second->json('data.4.title'))->toBe('Note 1')
            ->and($second->json('meta.next_cursor'))->toBeNull();
    });

    it('honours limit up to 100', function () {
        expect($this->getJson('/api/v1/kernel-notes?limit=7')->json('data'))->toHaveCount(7)
            ->and($this->getJson('/api/v1/kernel-notes?limit=100')->json('data'))->toHaveCount(30);
    });

    it('loses no row when many rows share the value they are sorted by', function () {
        Note::query()->update(['title' => 'Same']);
        Note::query()->whereIn('id', ['01hz0000000000000000000001', '01hz0000000000000000000002'])->update(['title' => 'First']);

        $seen = [];
        $cursor = null;
        do {
            $page = $this->getJson('/api/v1/kernel-notes/by-title?limit=7'.($cursor === null ? '' : '&cursor='.$cursor))->assertOk();
            $seen = [...$seen, ...$page->json('data.*.id')];
            $cursor = $page->json('meta.next_cursor');
        } while ($cursor !== null);

        expect($seen)->toHaveCount(30)
            ->and(array_unique($seen))->toHaveCount(30)
            ->and(array_slice($seen, 0, 2))->toBe(['01hz0000000000000000000001', '01hz0000000000000000000002']);
    });

    it('refuses a cursor of another list', function () {
        $foreign = base64_encode((string) json_encode(['title' => 'Same', '_pointsToNextItems' => true]));

        $this->getJson('/api/v1/kernel-notes?cursor='.$foreign)->assertValidationFailed(['cursor']);
    });

    it('refuses a cursor written by hand with values that are no position', function (mixed $id) {
        $forged = base64_encode((string) json_encode(['kernel_test_notes.id' => $id, '_pointsToNextItems' => true]));

        $this->getJson('/api/v1/kernel-notes?cursor='.$forged)->assertValidationFailed(['cursor']);
    })->with(['null' => [null], 'a list' => [['x']], 'an object' => [['a' => ['b' => 1]]]]);

    it('refuses a limit or a cursor that is not valid', function (string $query, string $field) {
        $this->getJson('/api/v1/kernel-notes?'.$query)->assertValidationFailed([$field]);
    })->with([
        ['limit=101', 'limit'],
        ['limit=0', 'limit'],
        ['limit=many', 'limit'],
        ['cursor=not-a-cursor', 'cursor'],
    ]);
});

describe('Idempotency-Key', function () {
    it('answers a repeated request with the first response and creates nothing new', function () {
        $first = $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();
        $again = $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();

        expect($again->json())->toBe($first->json())
            ->and($again->headers->get('Idempotency-Replayed'))->toBe('true')
            ->and($first->headers->has('Idempotency-Replayed'))->toBeFalse()
            ->and(Note::query()->count())->toBe(1);
    });

    it('runs every request when there is no key', function () {
        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'])->assertCreated();
        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'])->assertCreated();

        expect(Note::query()->count())->toBe(2);
    });

    it('refuses a key that was used for another body', function () {
        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();

        $this->postJson('/api/v1/kernel-notes', ['title' => 'Food'], ['Idempotency-Key' => 'key-1'])->assertApiError(422, 'idempotency_key_reused');
        expect(Note::query()->count())->toBe(1);
    });

    it('refuses a second request while the first is still running', function () {
        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();
        IdempotencyKey::query()->update(['response_status' => null, 'response_body' => null]);

        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertApiError(409, 'idempotency_in_progress');
    });

    it('keeps the key free after a refused request, so the client can correct and resend', function () {
        $this->postJson('/api/v1/kernel-notes', [], ['Idempotency-Key' => 'key-1'])->assertValidationFailed(['title']);
        $this->postJson('/api/v1/kernel-notes/refused', [], ['Idempotency-Key' => 'key-2'])->assertApiError(409, 'conflict');

        expect(IdempotencyKey::query()->count())->toBe(0);
        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();
    });

    it('never runs a request again that failed half way', function () {
        $first = $this->withHeader('Idempotency-Key', 'crash-1')->postJson('/api/v1/kernel-notes/crashed')->assertApiError(500, 'server_error');
        $again = $this->withHeader('Idempotency-Key', 'crash-1')->postJson('/api/v1/kernel-notes/crashed')->assertApiError(500, 'server_error');

        $again->assertHeader('Idempotency-Replayed', 'true');
        expect($first->headers->has('Idempotency-Replayed'))->toBeFalse()
            ->and(Note::query()->where('title', 'Written before the crash')->count())->toBe(1);
    });

    it('keeps keys apart per workspace', function () {
        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();

        app(WorkspaceContext::class)->bindId(strtolower((string) Str::ulid()));
        $other = $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();

        expect($other->headers->has('Idempotency-Replayed'))->toBeFalse()
            ->and(Note::query()->count())->toBe(1);
    });

    it('refuses an empty or oversized key and forgets keys after a day', function () {
        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => str_repeat('k', 256)])->assertValidationFailed(['Idempotency-Key']);

        $this->postJson('/api/v1/kernel-notes', ['title' => 'Rent'], ['Idempotency-Key' => 'key-1'])->assertCreated();
        $this->travel(25)->hours();
        $this->artisan('model:prune', ['--model' => [IdempotencyKey::class]]);

        expect(IdempotencyKey::query()->count())->toBe(0);
    });
});
