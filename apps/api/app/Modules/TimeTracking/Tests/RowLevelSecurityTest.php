<?php

use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

it('shows and changes only the rows of the bound workspace', function () {
    [$first, $second] = [Tenants::workspace(), Tenants::workspace()];
    foreach ([$first, $second] as $workspace) {
        Features::enable($workspace, 'time_tracking');
        timeOf($workspace, projectOf($workspace));
    }
    $context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
    $theirs = $context->runAs($second, fn () => DB::table('projects')->value('id'));
    $flags = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'time_entries'");
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table('time_entries')->count())->toBe(0);

    $context->runAs($first, function () use ($first, $second, $theirs) {
        $fails = fn (string $code) => fn (QueryException $e) => expect($e->getCode())->toBe($code);
        $row = (array) DB::table('time_entries')->sole();
        expect($row['workspace_id'])->toBe($first->id)
            ->and(DB::table('time_entries')->where('workspace_id', $second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table('time_entries')->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $second->id])))->toThrow($fails('42501'))
            ->and(fn () => DB::transaction(fn () => DB::table('time_entries')->update(['project_id' => $theirs])))->toThrow($fails('23503'))
            ->and(fn () => DB::transaction(fn () => DB::table('time_entries')->update(['minutes' => 0])))->toThrow($fails('23514'));
    });

    // As the role the application has in production.
    $client = Tenants::as($this, $first->owner, $first);
    $project = $client->getJson('/api/v1/projects')->assertOk()->json('data.0.id');
    $id = $client->postJson('/api/v1/time-entries', ['project_id' => $project, 'minutes' => 5])->assertCreated()->json('data.id');
    $client->patchJson("/api/v1/time-entries/{$id}", ['minutes' => 6])->assertOk();
    $client->getJson('/api/v1/time-entries')->assertOk()->assertJsonPath('meta.totals.minutes', 66);
    $client->deleteJson("/api/v1/time-entries/{$id}")->assertNoContent();
});
