<?php

use App\Modules\Categories\Actions\SaveTag;
use App\Modules\Categories\Actions\SeedDefaultCategories;
use App\Modules\Categories\Actions\SyncTags;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Testing\TaggableNote;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Kernel\Testing\TenantFixtureTable;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The safety net under the application scope: raw queries, as code that forgot the scope would make them.
beforeEach(function () {
    TenantFixtureTable::create('taggable_test_notes');
    $this->morphMap = Relation::morphMap();
    Relation::morphMap(['taggable_note' => TaggableNote::class]);

    $this->first = Tenants::workspace();
    $this->second = Tenants::workspace();
    foreach ([$this->first, $this->second] as $workspace) {
        Tenants::within($workspace, function () {
            $tag = app(SaveTag::class)->handle(null, 'Travel');
            app(SyncTags::class)->handle(TaggableNote::query()->create(['title' => 'Trip']), [$tag->id]);
        }, as: $workspace->owner);
    }
    $this->context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
});

afterEach(fn () => Relation::morphMap($this->morphMap, merge: false));

it('has row-level security forced on every table', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
})->with(['categories', 'tags', 'taggables']);

it('shows and changes only the rows of the bound workspace', function (string $table) {
    expect(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->update(['updated_at' => now()]))->toBe(0)
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->limit(1)->update(['workspace_id' => $this->second->id])))->toThrow(QueryException::class);

        $row = (array) DB::table($table)->first();
        expect(fn () => DB::transaction(fn () => DB::table($table)->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id])))->toThrow(QueryException::class);
    });
})->with(['categories', 'tags', 'taggables']);

it('does not link rows across workspaces, whatever the code says', function () {
    [$category, $tag] = $this->context->runAs($this->second, fn () => [DB::table('categories')->whereNull('parent_id')->where('kind', 'expense')->value('id'), DB::table('tags')->value('id')]);

    $this->context->runAs($this->first, function () use ($category, $tag) {
        expect(fn () => DB::transaction(fn () => DB::table('categories')->where('kind', 'expense')->whereNotNull('parent_id')->update(['parent_id' => $category])))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => DB::table('taggables')->update(['tag_id' => $tag])))->toThrow(QueryException::class);
    });
});

it('works as the role the application has in production', function () {
    $workspace = Tenants::workspace();
    $client = Tenants::as($this, $workspace->owner, $workspace);
    $parent = $client->postJson('/api/v1/categories', ['name' => 'Pets', 'kind' => 'expense'])->assertCreated()->json('data.id');
    $child = $client->postJson('/api/v1/categories', ['name' => 'Vet', 'parent_id' => $parent])->assertCreated()->json('data.id');
    $client->postJson('/api/v1/categories/reorder', ['ids' => [$child]])->assertOk();
    $client->deleteJson("/api/v1/categories/{$child}")->assertNoContent();

    Tenants::within($workspace, function () use ($workspace) {
        $tag = app(SaveTag::class)->handle(null, 'Travel');
        app(SyncTags::class)->handle(TaggableNote::query()->create(['title' => 'Trip']), [$tag->id]);
        expect(app(SeedDefaultCategories::class)->handle())->toBe(0)->and(Category::query()->count())->toBeGreaterThan(50);
        $tag->delete();
        expect(DB::table('taggables')->where('workspace_id', $workspace->id)->count())->toBe(0);
    }, as: $workspace->owner);
});
