<?php

use App\Modules\Categories\Actions\DeleteCategory;
use App\Modules\Categories\Actions\FindOrCreateTags;
use App\Modules\Categories\Actions\UpdateCategory;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

// Two real connections. A second one sees only what is committed, so these tests leave the transaction of the test
// and clean up themselves.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace();
    $this->in = fn (Closure $callback) => Tenants::within($this->workspace, $callback, as: $this->workspace->owner);
    $this->category = ($this->in)(fn () => Category::query()->create(['kind' => 'expense', 'name' => 'Pets']));
    $this->resolve = fn () => ($this->in)(fn () => DB::transaction(fn () => app(EntryCategories::class)->one($this->category->id, 'expense')));
    // The callback on the second connection.
    config(['database.connections.second' => config('database.connections.pgsql')]);
    $this->second = function (Closure $callback) {
        DB::setDefaultConnection('second');
        try {
            return $callback();
        } finally {
            DB::setDefaultConnection('pgsql');
        }
    };
    // Another process that runs the statement in a transaction, keeps it open for half a second and then ends it.
    $this->meanwhile = function (string $sql, array $bindings, string $end = 'commit'): InvokedProcess {
        $process = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $sql, $bindings, $end])])->start([PHP_BINARY, '-r', <<<'PHP'
            [$db, $workspace, $sql, $bindings, $end] = json_decode(getenv('TEST_DB'), true);
            $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
            $pdo->prepare("select set_config('app.workspace_id', ?, false)")->execute([$workspace]);
            $pdo->beginTransaction();
            $pdo->prepare($sql)->execute($bindings);
            echo 'held';
            usleep(500_000);
            $end === 'commit' ? $pdo->commit() : $pdo->rollBack();
            PHP]);
        $process->waitUntil(fn (string $type, string $output) => $output === 'held');

        return $process;
    };
});

afterEach(function () {
    DB::purge('second');
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('keeps a category as it is until the entry in it is written', function () {
    $change = fn (string $action, mixed ...$with) => fn () => ($this->in)(fn () => app($action)->handle($this->category, ...$with));
    ($this->second)(function () {
        DB::beginTransaction();
        ($this->in)(fn () => app(EntryCategories::class)->one($this->category->id, 'expense'));
    });
    DB::statement("set lock_timeout = '100ms'");
    $waits = fn (QueryException $e) => expect($e->getCode())->toBe('55P03');

    expect($change(UpdateCategory::class, ['kind' => 'income']))->toThrow($waits)
        ->and($change(DeleteCategory::class))->toThrow($waits)
        // Also a change that forgets to lock first.
        ->and(fn () => ($this->in)(fn () => DB::table('categories')->where('id', $this->category->id)->update(['kind' => 'income'])))->toThrow($waits)
        // A new name has nothing to wait for.
        ->and($change(UpdateCategory::class, ['name' => 'Cats'])()->name)->toBe('Cats');

    ($this->second)(fn () => DB::commit());
    expect($change(UpdateCategory::class, ['kind' => 'income'])()->kind)->toBe('income');
});

it('waits for a change of the category and decides on what it left', function (string $sql, string $message) {
    $other = ($this->meanwhile)($sql, [$this->category->id]);

    expect($this->resolve)->toThrow(fn (ApiException $e) => expect($e->status)->toBe(422)
        ->and($e->details['fields'])->toBe(['category_id' => [__('categories::errors.'.$message)]]));
    expect($other->wait()->errorOutput())->toBe('');
})->with([
    'another kind' => ["update categories set kind = 'income' where id = ?", 'category_of_other_kind'],
    'deleted' => ['delete from categories where id = ?', 'category_unknown'],
]);

it('needs the transaction of the caller', function () {
    expect(fn () => ($this->in)(fn () => app(EntryCategories::class)->one($this->category->id, 'expense')))->toThrow(LogicException::class);
});

it('gives two that ask for a new tag at once the same one', function (string $end) {
    $id = Str::lower((string) Str::ulid());
    $other = ($this->meanwhile)('insert into tags (id, workspace_id, name, name_key) values (?, ?, ?, ?)', [$id, $this->workspace->id, 'رحلة', Tag::keyOf('رحلة')], $end);

    $tag = ($this->in)(fn () => app(FindOrCreateTags::class)->handle(['رحله']))->sole();

    expect($other->wait()->errorOutput())->toBe('')
        // The other one gave up: then it is made here.
        ->and($tag->id === $id)->toBe($end === 'commit')
        ->and(($this->in)(fn () => Tag::query()->count()))->toBe(1);
})->with(['commit', 'rollback']);
