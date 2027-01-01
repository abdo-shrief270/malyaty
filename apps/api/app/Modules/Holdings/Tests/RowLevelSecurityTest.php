<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

// The safety net under the application scope, and the module as the role the application has in production.
beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    Rates::feed('2026-10-14', ['EGP' => '50']);
    [$this->first, $this->second] = [Tenants::workspace(attributes: ['base_currency' => 'EGP']), Tenants::workspace(attributes: ['base_currency' => 'EGP'])];
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'holdings', 'scheduled');
        holdingOf($workspace);
        Metals::own($workspace, '2026-10-15', 620000);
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
})->with(['holdings', 'holding_valuations', 'metal_prices']);

it('has prices for everybody that no workspace can change', function () {
    Metals::feed('2026-10-14', '3110.34768');
    $this->context->runAs($this->first, function () {
        $ofFeed = fn () => DB::table('metal_prices')->whereNull('workspace_id');
        expect($ofFeed()->count())->toBe(1)->and($ofFeed()->update(['price_per_gram' => '1']))->toBe(0)->and($ofFeed()->delete())->toBe(0);
    });
});

it('points at no holding of another workspace, whatever the code says', function () {
    $theirs = $this->context->runAs($this->second, fn () => DB::table('holdings')->value('id'));
    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table('holding_valuations')->update(['holding_id' => $theirs, 'valued_on' => '2026-01-01'])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503')));
});

it('works as the role the application has in production', function () {
    $client = fn () => Tenants::as($this, $this->first->owner, $this->first);
    $account = Accounts::make($this->first);
    $id = $client()->postJson('/api/v1/holdings', ['type' => 'certificate', 'name' => 'X', 'purchase_amount' => money(100000), 'return_rate' => '12', 'payout_frequency' => 'monthly', 'matures_on' => '2027-10-15', 'payout_account_id' => $account->id])
        ->assertCreated()->assertJsonPath('data.payout.status', 'planned')->json('data.id');
    $client()->withHeader('Idempotency-Key', 'a')->postJson("/api/v1/holdings/{$id}/valuations", ['amount' => money(5)])->assertCreated();
    $client()->patchJson("/api/v1/holdings/{$id}", ['return_rate' => '24'])->assertOk()->assertJsonPath('data.payout.amount', money(2000));
    $client()->putJson('/api/v1/metal-prices/override', ['metal' => 'gold', 'karat' => 24, 'price_per_gram' => money(5)])->assertOk();
    foreach (['holdings', 'metal-prices', 'net-worth', 'net-worth/history', 'dashboard'] as $path) {
        $client()->getJson("/api/v1/{$path}")->assertOk()->assertContract();
    }
    $client()->deleteJson("/api/v1/holdings/{$id}")->assertNoContent();
});
