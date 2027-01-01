<?php

use App\Modules\CreditCards\Models\CardReward;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    [$this->first, $this->second] = [Tenants::workspace(), Tenants::workspace()];
    foreach ([$this->first, $this->second] as $workspace) {
        $card = cardOf($workspace);
        Tenants::within($workspace, fn () => CardReward::query()->create(['account_id' => $card->id, 'currency' => $card->currency, 'kind' => 'points', 'value' => 1, 'earned_on' => '2026-01-01']));
    }
    RestrictedDatabaseRole::assume();
});

it('shows and changes only the rows of the bound workspace', function (string $table) {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])->and(DB::table($table)->count())->toBe(0);

    app(WorkspaceContext::class)->runAs($this->first, function () use ($table) {
        expect(DB::table($table)->distinct()->pluck('workspace_id')->all())->toBe([$this->first->id])
            ->and(DB::table($table)->where('workspace_id', $this->second->id)->delete())->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::table($table)->update(['workspace_id' => $this->second->id])))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('42501'));
    });
})->with(['credit_cards', 'card_statements', 'card_rewards']);

it('finds the cards of every workspace for the daily job', function () {
    $this->artisan('cards:close', ['--all' => true])->expectsOutputToContain('2 workspace(s) queued')->assertSuccessful();
});
