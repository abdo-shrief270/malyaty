<?php

use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\CrossWorkspaceWrite;
use App\Modules\Kernel\Tenancy\NoWorkspaceBound;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Models\Note;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    TenantFixtureTable::create();
    $this->context = app(WorkspaceContext::class);
    $this->first = strtolower((string) Str::ulid());
    $this->second = strtolower((string) Str::ulid());
});

it('gives models a ULID key and fills workspace_id from the bound workspace', function () {
    $this->context->bindId($this->first);

    $note = Note::query()->create(['title' => 'Mine']);

    expect($note->id)->toMatch('/^[0-9a-z]{26}$/')
        ->and($note->workspace_id)->toBe($this->first);
});

it('shows a workspace only its own rows', function () {
    $this->context->runAs($this->first, fn () => Note::query()->create(['title' => 'First']));
    $this->context->runAs($this->second, fn () => Note::query()->create(['title' => 'Second']));

    $this->context->bindId($this->second);

    expect(Note::query()->pluck('title')->all())->toBe(['Second'])
        ->and(Note::query()->where('title', 'First')->exists())->toBeFalse();
});

it('cannot find, update or delete a row of another workspace by its id', function () {
    $foreign = $this->context->runAs($this->first, fn () => Note::query()->create(['title' => 'First']));

    $this->context->bindId($this->second);

    expect(Note::query()->find($foreign->id))->toBeNull()
        ->and(Note::query()->whereKey($foreign->id)->update(['title' => 'Stolen']))->toBe(0)
        ->and(Note::query()->whereKey($foreign->id)->delete())->toBe(0);

    $this->context->bindId($this->first);
    expect(Note::query()->find($foreign->id)->title)->toBe('First');
});

it('refuses to read or write tenant rows with no workspace bound', function () {
    expect(fn () => Note::query()->get())->toThrow(NoWorkspaceBound::class)
        ->and(fn () => Note::query()->create(['title' => 'Nowhere']))->toThrow(NoWorkspaceBound::class);
});

it('refuses to create a row in another workspace or to move one', function () {
    $this->context->bindId($this->first);
    $note = Note::query()->create(['title' => 'Mine']);

    expect(fn () => Note::query()->create(['title' => 'Theirs', 'workspace_id' => $this->second]))->toThrow(CrossWorkspaceWrite::class)
        ->and(fn () => $note->update(['workspace_id' => $this->second]))->toThrow(CrossWorkspaceWrite::class);
});

it('restores the previous workspace and member after runAs, even when the callback fails', function () {
    $this->context->bindId($this->first);
    $this->context->actingAs('user-1', 'owner', ['kernel_notes.view']);

    $inside = $this->context->runAs($this->second, fn () => [$this->context->id(), $this->context->can('kernel_notes.view')]);
    try {
        $this->context->runAs($this->second, fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect($inside)->toBe([$this->second, false])
        ->and($this->context->id())->toBe($this->first)
        ->and($this->context->userId())->toBe('user-1')
        ->and($this->context->role())->toBe('owner')
        ->and($this->context->can('kernel_notes.view'))->toBeTrue()
        ->and($this->context->can('kernel_notes.manage'))->toBeFalse()
        ->and(DB::scalar("select current_setting('app.workspace_id', true)"))->toBe($this->first);
});

it('shows the first error when the database refuses every statement after it', function (Closure $run) {
    $this->context->bindId($this->first);
    $this->context->actingAs('user-1', 'owner', []);

    // Inside a transaction: after a failed statement PostgreSQL takes nothing until it is rolled back.
    expect(fn () => DB::transaction(fn () => $run($this->context, $this->second, fn () => DB::select('select 1/0'))))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('22012'));

    expect($this->context->id())->toBe($this->first)->and($this->context->userId())->toBe('user-1')->and($this->context->bypassing())->toBeFalse()
        ->and(DB::scalar("select current_setting('app.workspace_id', true)"))->toBe($this->first)
        ->and((string) DB::scalar("select current_setting('app.tenancy_bypass', true)"))->toBe('');
})->with([
    'runAs' => [fn (WorkspaceContext $context, string $other, Closure $fail) => $context->runAs($other, $fail)],
    'withoutTenancy' => [fn (WorkspaceContext $context, string $other, Closure $fail) => $context->withoutTenancy($fail)],
    'when it cannot even start' => [function (WorkspaceContext $context, string $other, Closure $fail) {
        try {
            $fail();
        } catch (QueryException $e) {
            foreach ([fn () => $context->runAs($other, fn () => null), fn () => $context->withoutTenancy(fn () => null)] as $late) {
                expect($late)->toThrow(QueryException::class);
            }
            expect($context->id())->not->toBe($other)->and($context->bypassing())->toBeFalse();

            throw $e;
        }
    }],
]);

it('crosses workspaces only inside withoutTenancy', function () {
    $this->context->runAs($this->first, fn () => Note::query()->create(['title' => 'First']));
    $this->context->runAs($this->second, fn () => Note::query()->create(['title' => 'Second']));

    $all = $this->context->withoutTenancy(fn () => Note::query()->orderBy('title')->pluck('title')->all());

    expect($all)->toBe(['First', 'Second'])
        ->and($this->context->bypassing())->toBeFalse()
        ->and(fn () => Note::query()->get())->toThrow(NoWorkspaceBound::class);
});

describe('row-level security, the second line behind the scope', function () {
    beforeEach(function () {
        $this->context->runAs($this->first, fn () => Note::query()->create(['title' => 'First']));
        $this->context->runAs($this->second, fn () => Note::query()->create(['title' => 'Second']));
        RestrictedDatabaseRole::assume();
    });

    it('hides other workspaces from a query that forgot the scope', function () {
        $this->context->bindId($this->second);

        expect(DB::table('kernel_test_notes')->pluck('title')->all())->toBe(['Second'])
            ->and(Note::query()->withoutGlobalScopes()->pluck('title')->all())->toBe(['Second']);
    });

    it('returns nothing when no workspace is set on the connection', function () {
        $this->context->forget();

        expect(DB::table('kernel_test_notes')->count())->toBe(0);
    });

    it('refuses a raw insert or update into another workspace', function () {
        $this->context->bindId($this->second);

        expect(DB::table('kernel_test_notes')->where('title', 'First')->update(['title' => 'Stolen']))->toBe(0);

        DB::beginTransaction();
        try {
            expect(fn () => DB::table('kernel_test_notes')->insert([
                'id' => strtolower((string) Str::ulid()), 'workspace_id' => $this->first, 'title' => 'Planted',
            ]))->toThrow(QueryException::class, 'row-level security');
        } finally {
            DB::rollBack();
        }
    });

    it('lets the platform through only while tenancy is switched off', function () {
        $this->context->forget();

        expect($this->context->withoutTenancy(fn () => DB::table('kernel_test_notes')->count()))->toBe(2)
            ->and(DB::table('kernel_test_notes')->count())->toBe(0);
    });
});

it('filters private rows with visibleTo: shared rows plus the user\'s own', function () {
    $this->context->bindId($this->first);
    Note::query()->create(['title' => 'Shared']);
    Note::query()->create(['title' => 'Mine', 'visibility' => 'private', 'owner_user_id' => '01aaaaaaaaaaaaaaaaaaaaaaaa']);
    Note::query()->create(['title' => 'Theirs', 'visibility' => 'private', 'owner_user_id' => '01bbbbbbbbbbbbbbbbbbbbbbbb']);

    $visible = Note::query()->visibleTo('01aaaaaaaaaaaaaaaaaaaaaaaa')->orderBy('title')->pluck('title')->all();
    $theirs = Note::query()->where('title', 'Theirs')->sole();

    expect($visible)->toBe(['Mine', 'Shared'])
        ->and(Note::query()->visibleTo('01cccccccccccccccccccccccc')->pluck('title')->all())->toBe(['Shared'])
        ->and($theirs->isVisibleTo('01aaaaaaaaaaaaaaaaaaaaaaaa'))->toBeFalse()
        ->and($theirs->isVisibleTo('01bbbbbbbbbbbbbbbbbbbbbbbb'))->toBeTrue();
});

it('reads and writes Money over an amount column and a currency column', function () {
    $this->context->bindId($this->first);

    $note = Note::query()->create(['title' => 'Priced', 'price' => Money::of(125050, 'EGP')]);
    $fresh = Note::query()->findOrFail($note->id);

    expect($fresh->price->toArray())->toBe(['amount' => 125050, 'currency' => 'EGP'])
        ->and($fresh->getRawOriginal('price_amount'))->toBe(125050)
        ->and(Note::query()->create(['title' => 'Free'])->refresh()->price)->toBeNull();
});
