<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

// The safety net under the application scope. All of it is done as the role the application has in production.
beforeEach(function () {
    $this->travelTo('2027-02-09 09:00:00');
    [$this->first, $this->second] = [Tenants::workspace(attributes: ['base_currency' => 'EGP']), Tenants::workspace(attributes: ['base_currency' => 'EGP'])];
    RestrictedDatabaseRole::assume();
    foreach ([$this->first, $this->second] as $workspace) {
        $client = fn () => Tenants::as($this, $workspace->owner, $workspace);
        Features::enable($workspace, 'zakat');
        Metals::own($workspace, '2027-02-09', 620000);
        $account = Accounts::make($workspace, openingBalance: 100000000);
        $client()->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => '2026-02-18'])->assertOk();
        $id = $client()->postJson('/api/v1/zakat/calculate')->assertCreated()->json('data.id');
        $client()->postJson("/api/v1/zakat/calculations/{$id}/pay", ['account_id' => $account->id, 'amount' => money(500)])->assertCreated();
        foreach (['zakat', 'zakat/profile', 'zakat/calculations'] as $path) {
            $client()->getJson("/api/v1/{$path}")->assertOk()->assertContract();
        }
    }
    $this->context = app(WorkspaceContext::class);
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
})->with(['zakat_profiles', 'zakat_calculations', 'zakat_payments']);
