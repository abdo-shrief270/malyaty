<?php

use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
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
        Features::enable($workspace, 'projects', 'invoicing');
        $project = projectOf($workspace);
        $milestone = milestoneOf($workspace, $project, 100);
        invoiceOf($workspace, ['project_id' => $project->id, 'items' => [['description' => 'x', 'milestone_id' => $milestone->id]]], isIssued: true);
    }
    $context = app(WorkspaceContext::class);
    RestrictedDatabaseRole::assume();
    $theirs = $context->runAs($second, fn () => [
        'invoices' => ['due_id' => DB::table('dues')->value('id')], 'invoice_items' => ['position' => 5, 'invoice_id' => DB::table('invoices')->value('id')], 'invoice_work' => ['invoice_item_id' => DB::table('invoice_items')->value('id')],
    ]);
    foreach (['invoice_settings', 'invoices', 'invoice_items', 'invoice_work'] as $table) {
        $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
        expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table($table)->count())->toBe(0);

        $context->runAs($first, function () use ($first, $second, $table, $theirs) {
            $fails = fn (string $code) => fn (QueryException $e) => expect($e->getCode())->toBe($code);
            $row = (array) DB::table($table)->sole();
            expect($row['workspace_id'])->toBe($first->id)
                ->and(DB::table($table)->where('workspace_id', $second->id)->update(['updated_at' => now()]))->toBe(0)
                ->and(fn () => DB::transaction(fn () => DB::table($table)->insert([...$row, 'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $second->id])))->toThrow($fails('42501'));
            if (isset($theirs[$table])) {
                expect(fn () => DB::transaction(fn () => DB::table($table)->update($theirs[$table])))->toThrow($fails('23503'));
            }
        });
    }

    // As the role the application has in production.
    $client = Tenants::as($this, $first->owner, $first);
    $id = $client->getJson('/api/v1/invoices')->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
    $client->postJson("/api/v1/invoices/{$id}/void")->assertOk();
    $client->patchJson('/api/v1/invoice-settings', ['due_days' => 5])->assertOk();
});

it('refuses rows that contradict themselves', function () {
    $workspace = Tenants::workspace();
    Features::enable($workspace, 'projects', 'invoicing');
    $project = projectOf($workspace);
    $milestone = milestoneOf($workspace, $project, 100);
    $of = fn (?string $milestoneId = null) => invoiceOf($workspace, ['project_id' => $project->id, 'items' => [['description' => 'x', ...($milestoneId === null ? ['unit_amount' => Money::of(5, 'EGP')] : ['milestone_id' => $milestoneId])]]]);
    [$invoice, $other] = [$of($milestone->id), $of()];
    $item = DB::table('invoice_items')->where('invoice_id', $other->id)->value('id');
    $bad = [
        fn () => DB::table('invoices')->update(['status' => 'sent']),
        fn () => DB::table('invoices')->update(['total_amount' => 7]),
        fn () => DB::table('invoices')->update(['number' => 'same']),
        fn () => DB::table('invoice_items')->update(['quantity' => 0]),
        fn () => DB::table('invoice_work')->update(['milestone_id' => null]),
        fn () => DB::table('invoice_work')->insert([...(array) DB::table('invoice_work')->sole(), 'id' => Str::lower((string) Str::ulid()), 'invoice_id' => $other->id, 'invoice_item_id' => $item]),
        fn () => DB::table('invoice_settings')->insert(['id' => Str::lower((string) Str::ulid()), 'workspace_id' => $workspace->id, 'default_language' => 'ar', 'next_number' => 0]),
    ];
    foreach ($bad as $change) {
        expect(fn () => DB::transaction($change))->toThrow(QueryException::class);
    }
    expect($invoice->status)->toBe('draft');
});
