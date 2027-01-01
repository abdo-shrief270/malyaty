<?php

use App\Modules\Assistant\Actions\PrepareAction;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Tools\LogAsset;
use App\Modules\CostCenters\Actions\CompleteAssetReminder;
use App\Modules\CostCenters\Actions\DeleteCostCenter;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/WorkHelpers.php';

// As CardConcurrencyTest: the card is approved in another process, which sees only what is committed.
beforeEach(function () {
    DB::rollBack();
    working($this);
    Features::enable($this->workspace, 'cost_centers');
    $this->car = made($this, 'cost-centers', ['type' => 'vehicle', 'name' => 'Nissan']);
    $this->fuel = ['cost_center_id' => $this->car['id'], 'litres' => '40', 'odometer' => 52300, 'amount' => '600', 'account_id' => $this->cash->id];
    // Holds something, lets the card come and wait for it, then works on. Gives what became of the card.
    $this->meanwhile = function (array $action, Closure $hold, Closure $work): string {
        DB::beginTransaction();
        $process = Tenants::within($this->workspace, function () use ($hold, $work, $action) {
            $held = $hold();
            $process = Process::timeout(60)->env(['CONCURRENT_CONFIRM' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $action['id']])])
                ->start([PHP_BINARY, __DIR__.'/ConcurrentConfirm.php']);
            $isWaiting = fn (): bool => DB::scalar('select exists (select 1 from pg_locks where not granted and pg_backend_pid() = any (pg_blocking_pids(pid)))');
            while (! $isWaiting() && $process->running()) {
                $process->ensureNotTimedOut();
                usleep(20_000);
            }
            expect($process->running())->toBeTrue($process->output().$process->errorOutput());
            $work($held);

            return $process;
        }, as: $this->owner);
        DB::commit();
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return $result->output();
    };
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

it('waits for who deletes the car, and leaves no expense behind', function () {
    $action = proposed($this, 'log_asset', $this->fuel);
    expect(($this->meanwhile)($action, fn () => CostCenter::query()->lockForUpdate()->findOrFail($this->car['id']), fn (CostCenter $car) => app(DeleteCostCenter::class)->handle($car)))->toBe('assistant_action_failed')
        ->and(transactionsOf($this))->toBe(0);
});

it('writes fuel down while the card of another fill is being prepared', function () {
    $action = proposed($this, 'log_asset', $this->fuel);
    // The same account and the same car. What is prepared is taken back, and the other one goes on with what is saved.
    $prepare = fn () => app(PrepareAction::class)->handle(new LogAsset, [...$this->fuel, 'odometer' => 60000, 'date' => now($this->workspace->timezone)->toDateString()], InnerApi::for($this->owner, $this->workspace));
    expect(($this->meanwhile)($action, fn () => DB::table('accounts')->where('id', $this->cash->id)->lockForUpdate()->first(), $prepare))->toBe('done')
        ->and(array_column(read($this, "cost-centers/{$this->car['id']}/logs"), 'odometer'))->toBe([52300])->and(transactionsOf($this))->toBe(1);
});

it('marks a reminder as done once when two say so', function () {
    $reminder = made($this, "cost-centers/{$this->car['id']}/reminders", ['title' => 'Licence', 'due_on' => '2026-01-05']);
    $action = proposed($this, 'save_asset_reminder', ['cost_center_id' => $this->car['id'], 'reminder_id' => $reminder['id'], 'done' => true]);
    expect(($this->meanwhile)($action, fn () => AssetReminder::query()->lock('for no key update')->findOrFail($reminder['id']), fn (AssetReminder $held) => app(CompleteAssetReminder::class)->handle($held)))->toBe('assistant_action_failed');
});
