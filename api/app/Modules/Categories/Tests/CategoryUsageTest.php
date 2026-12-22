<?php

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->workspace = Tenants::workspace();
    $this->client = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace);
    $this->used = ($this->client)()->postJson('/api/v1/categories', ['name' => 'Used', 'kind' => 'expense'])->json('data.id');
    $this->free = ($this->client)()->postJson('/api/v1/categories', ['name' => 'Free', 'kind' => 'expense'])->json('data.id');
});

it('asks the modules whether a category is in use before it is deleted or changes its kind', function () {
    $asked = [];
    app(CategoryUsage::class)->register('fake_ledger', function (string $id) use (&$asked): bool {
        $asked[] = [$id, app(WorkspaceContext::class)->id()];

        return $id === $this->used;
    });
    app(CategoryUsage::class)->register('fake_budgets', fn (string $id): bool => false);

    ($this->client)()->deleteJson("/api/v1/categories/{$this->used}")->assertApiError(409, 'category_in_use')->assertContract();
    ($this->client)()->patchJson("/api/v1/categories/{$this->used}", ['kind' => 'income'])->assertApiError(409, 'category_in_use')->assertContract();
    // What the client is told to do instead works, and so does everything that leaves the entries as they are.
    ($this->client)()->patchJson("/api/v1/categories/{$this->used}", ['is_archived' => true, 'name' => 'Renamed'])->assertOk();

    ($this->client)()->patchJson("/api/v1/categories/{$this->free}", ['kind' => 'income'])->assertOk();
    ($this->client)()->deleteJson("/api/v1/categories/{$this->free}")->assertNoContent();

    expect($asked)->toContain([$this->used, $this->workspace->id], [$this->free, $this->workspace->id]);
    Tenants::within($this->workspace, fn () => expect(Category::query()->find($this->used)->kind)->toBe('expense')->and(Category::query()->find($this->free))->toBeNull());
});

it('refuses to delete a category a foreign key points at, also without a registered check', function () {
    DB::statement('create table category_test_lines (category_id char(26) references categories (id))');
    DB::table('category_test_lines')->insert(['category_id' => $this->used]);

    ($this->client)()->deleteJson("/api/v1/categories/{$this->used}")->assertApiError(409, 'category_in_use')->assertContract();
    ($this->client)()->deleteJson("/api/v1/categories/{$this->free}")->assertNoContent();

    expect(Tenants::within($this->workspace, fn () => Category::query()->find($this->used)))->not->toBeNull();
});
