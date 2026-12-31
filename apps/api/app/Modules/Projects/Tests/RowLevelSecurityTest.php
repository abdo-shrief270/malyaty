<?php

use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

// The safety net under the application scope: raw queries, as code that forgot the scope would make them.
beforeEach(function () {
    [$this->first, $this->second] = [Tenants::workspace(attributes: ['base_currency' => 'EGP']), Tenants::workspace()];
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'projects');
        milestoneOf($workspace, projectOf($workspace), isDue: true);
    }
    $this->context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
});

it('shows and changes only the rows of the bound workspace', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table($table)->count())->toBe(0);

    $this->context->runAs($this->first, function () use ($table) {
        $violates = fn (QueryException $e) => expect($e->getCode())->toBe('42501');
        $row = (array) DB::table($table)->first();
        expect(DB::table($table)->pluck('workspace_id')->unique()->values()->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->update(['updated_at' => now()]))->toBe(0)
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $this->second->id])))->toThrow($violates);
    });
})->with(['projects', 'project_milestones']);

it('points at nothing of another workspace, whatever the code says', function (string $table, string $column, string $target) {
    $theirs = $this->context->runAs($this->second, fn () => DB::table($target)->value('id'));

    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table($table)->update([$column => $theirs])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503')));
})->with([['projects', 'contact_id', 'contacts'], ['project_milestones', 'project_id', 'projects'], ['project_milestones', 'due_id', 'dues'], ['dues', 'project_id', 'projects']]);

it('works as the role the application has in production', function () {
    $client = Tenants::as($this, $this->first->owner, $this->first);
    $contact = $client->postJson('/api/v1/contacts', ['name' => 'Mona', 'is_client' => true])->assertCreated()->json('data.id');
    $project = $client->postJson('/api/v1/projects', ['contact_id' => $contact, 'name' => 'X', 'billing_type' => 'fixed'])->assertCreated()->json('data.id');
    $milestone = $client->postJson("/api/v1/projects/{$project}/milestones", ['title' => 'X', 'amount' => money(100)])->assertCreated()->json('data.id');
    $client->postJson("/api/v1/projects/{$project}/milestones/{$milestone}/due")->assertOk();
    $client->postJson("/api/v1/projects/{$project}/milestones/{$milestone}/undo")->assertOk();
    $client->deleteJson("/api/v1/projects/{$project}/milestones/{$milestone}")->assertNoContent();
    $client->getJson('/api/v1/projects')->assertOk()->assertJsonCount(2, 'data');
    $client->getJson("/api/v1/projects/{$project}/profitability")->assertOk();
});
