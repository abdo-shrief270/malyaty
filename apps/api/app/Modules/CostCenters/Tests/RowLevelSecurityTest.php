<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\CostCenters\Actions\AnnounceDueReminders;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Scheduled/Tests/Helpers.php';

// The safety net under the application scope: raw queries, as code that forgot the scope would make them.
beforeEach(function () {
    [$this->first, $this->second] = [Tenants::workspace(attributes: ['base_currency' => 'EGP']), Tenants::workspace(attributes: ['base_currency' => 'EGP'])];
    foreach ([$this->first, $this->second] as $workspace) {
        Features::enable($workspace, 'cost_centers', 'scheduled');
        $car = carOf($workspace);
        $account = Accounts::make($workspace);
        $this->accounts[$workspace->id] = $account->id;
        // The first one has no log, so that one of the other workspace could still get one.
        Transactions::expense($workspace, $account);
        fuelLogOf($workspace, $car, ['amount' => Money::of(5, 'EGP'), 'account_id' => $account->id]);
        reminderOf($workspace, $car, ['scheduled_item_id' => repeatingItem($workspace, $account, ['schedule' => ['frequency' => 'monthly', 'starts_on' => now()->addMonth()->toDateString()]])->id]);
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
})->with(['cost_centers', 'asset_logs', 'asset_reminders']);

it('points at nothing of another workspace, whatever the code says', function (string $table, string $column, string $target) {
    $theirs = $this->context->runAs($this->second, fn () => DB::table($target)->value('id'));

    $this->context->runAs($this->first, fn () => expect(fn () => DB::transaction(fn () => DB::table($table)->update([$column => $theirs])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503')));
})->with([
    ['asset_logs', 'cost_center_id', 'cost_centers'], ['asset_logs', 'transaction_id', 'transactions'], ['asset_reminders', 'cost_center_id', 'cost_centers'],
    ['asset_reminders', 'scheduled_item_id', 'scheduled_items'], ['transaction_lines', 'cost_center_id', 'cost_centers'],
]);

it('works as the role the application has in production', function () {
    $client = Tenants::as($this, $this->first->owner, $this->first);
    $car = $client->postJson('/api/v1/cost-centers', ['type' => 'vehicle', 'name' => 'X'])->assertCreated()->json('data.id');
    $path = "/api/v1/cost-centers/{$car}";
    $log = $client->postJson("{$path}/logs", ['odometer' => 1000, 'fuel_liters' => '5', 'amount' => money(100), 'account_id' => $this->accounts[$this->first->id]])->assertCreated()->json('data.id');
    $client->patchJson("{$path}/logs/{$log}", ['odometer' => 1001])->assertOk();
    $reminder = $client->postJson("{$path}/reminders", ['title' => 'X', 'due_odometer' => 1000, 'repeat_distance' => 5])->assertCreated()->assertJsonPath('data.state', 'late')->json('data.id');
    Tenants::within($this->first, fn () => app(AnnounceDueReminders::class)->handle());
    $client->postJson("{$path}/reminders/{$reminder}/snooze", ['until' => '2150-01-01'])->assertOk();
    $client->postJson("{$path}/reminders/{$reminder}/done")->assertOk()->assertJsonPath('data.due_odometer', 1006);
    foreach (['/summary', '/logs', '/reminders', ''] as $part) {
        $client->getJson($path.$part)->assertOk()->assertContract();
    }
    $client->deleteJson("{$path}/reminders/{$reminder}")->assertNoContent();
    $client->deleteJson("{$path}/logs/{$log}?cancel_transaction=true")->assertNoContent();
    $client->getJson('/api/v1/cost-centers')->assertOk()->assertJsonCount(2, 'data');
    // The line of the expense that was cancelled.
    $client->deleteJson($path)->assertApiError(409, 'cost_center_in_use');
});
