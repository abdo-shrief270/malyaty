<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Assistant\Actions\PrepareAction;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Toolbox;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Actions\DeleteHolding;
use App\Modules\Holdings\Actions\UpdateHolding;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Zakat\Actions\SaveZakatProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/WorkHelpers.php';

// As in CardConcurrencyTest: the card is approved in another process, which sees only what is committed.
beforeEach(function () {
    DB::rollBack();
    chatting($this);
    Features::enable($this->workspace, 'zakat', 'scheduled');
    $bank = Accounts::make($this->workspace, ['name' => 'Bank', 'type' => 'bank', 'currency' => 'EGP'], 99900000);
    Metals::own($this->workspace, now()->toDateString(), 620000);
    made($this, 'zakat/calculate', []);
    $this->ids = [
        'CASH' => $this->cash->id, 'BANK' => $bank->id, 'CAR' => made($this, 'holdings', ['type' => 'vehicle', 'name' => 'Car', 'worth' => egp(500000)])['id'],
        'CERT' => made($this, 'holdings', ['type' => 'certificate', 'name' => 'Platinum', 'purchase_amount' => egp(1000000), 'return_rate' => '18', 'payout_frequency' => 'monthly',
            'payout_account_id' => $this->cash->id, 'matures_on' => now()->addYears(2)->toDateString()])['id'],
    ];
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

/** One who holds a row, as everybody does who changes it, and whose own card is then prepared: all of it is done and taken back. */
function preparingWorth(string $model, string $key, string $tool, array $input): array
{
    return [fn (array $ids) => $model::query()->lockForUpdate()->findOrFail($ids[$key]), function (array $ids, object $owner, object $workspace) use ($tool, $input) {
        $writer = app(Toolbox::class)->writer($tool);
        $settled = $writer->settle(json_decode(strtr(json_encode($input), $ids), true), now()->toDateString());
        app(PrepareAction::class)->handle($writer, $settled, InnerApi::for($owner, $workspace));
    }];
}

it('waits for who is at the same thing or the same zakat, and neither waits for the other', function (string $tool, array $card, array $other, string $answer, ?Closure $then = null) {
    $action = proposed($this, $tool, json_decode(strtr(json_encode($card), $this->ids), true));
    [$hold, $does] = $other;

    DB::beginTransaction();
    $process = Tenants::within($this->workspace, function () use ($hold, $does, $action) {
        $hold($this->ids);
        $process = Process::timeout(60)->env(['CONCURRENT_CONFIRM' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $action['id']])])
            ->start([PHP_BINARY, __DIR__.'/ConcurrentConfirm.php']);
        $isWaiting = fn (): bool => DB::scalar('select exists (select 1 from pg_locks where not granted and pg_backend_pid() = any (pg_blocking_pids(pid)))');
        while (! $isWaiting() && $process->running()) {
            $process->ensureNotTimedOut();
            usleep(20_000);
        }
        expect($process->running())->toBeTrue($process->output().$process->errorOutput());
        $does($this->ids, $this->owner, $this->workspace);

        return $process;
    }, as: $this->owner);
    DB::commit();

    $result = $process->wait();
    expect($result->errorOutput())->toBe('')->and($result->output())->toBe($answer);
    $then?->call($this, $action['id']);
})->with([
    'a zakat that is paid while the rest of it is prepared' => [
        'pay_zakat', ['account_id' => 'BANK', 'amount' => '10'],
        preparingWorth(Account::class, 'BANK', 'pay_zakat', ['account_id' => 'BANK']),
        'done',
    ],
    // The turn of the member is the last lock of a payment, and the only one of the settings.
    'a zakat that is paid while another way to work it out is prepared' => [
        'pay_zakat', ['account_id' => 'BANK', 'amount' => '10'],
        preparingWorth(Account::class, 'BANK', 'save_zakat', ['keep' => true, 'calendar' => 'gregorian']),
        'done',
    ],
    'a choice about zakat while another one is saved' => [
        'save_zakat', ['counts' => [['type' => 'account', 'id' => 'CASH', 'counts' => false]]],
        [fn (array $ids) => app(SaveZakatProfile::class)->handle(['choices' => [['type' => 'account', 'id' => $ids['BANK'], 'counts' => false]]]), fn () => null],
        // It is shown again with another sum, and then both choices stand.
        'assistant_action_changed',
        function (string $action) {
            confirm($this, $action)->assertOk();
            expect(array_column(read($this, 'zakat/profile')['choices'], 'counts', 'name'))->toMatchArray(['Cash' => false, 'Bank' => false]);
        },
    ],
    'a certificate that changes while its end is prepared' => [
        'save_holding', ['holding_id' => 'CERT', 'yearly_rate' => '20'],
        preparingWorth(Holding::class, 'CERT', 'save_holding', ['holding_id' => 'CERT', 'ended_on' => now()->toDateString()]),
        'done',
    ],
    'a certificate that changes while the money of its account moves' => [
        'save_holding', ['holding_id' => 'CERT', 'pays_into' => 'BANK'],
        preparingWorth(Account::class, 'BANK', 'record_transfer', ['from_account_id' => 'CASH', 'to_account_id' => 'BANK', 'amount' => '5']),
        'done',
    ],
    'an estimate of what somebody deletes' => [
        'save_holding', ['holding_id' => 'CAR', 'worth' => '6000'],
        [fn (array $ids) => Holding::query()->lockForUpdate()->findOrFail($ids['CAR']), fn (array $ids) => app(DeleteHolding::class)->handle(Holding::query()->findOrFail($ids['CAR']))],
        'assistant_action_failed',
    ],
    'one that is deleted while it gets another name' => [
        'delete_record', ['type' => 'holding', 'id' => 'CAR'],
        [fn (array $ids) => Holding::query()->lockForUpdate()->findOrFail($ids['CAR']), fn (array $ids) => app(UpdateHolding::class)->handle(Holding::query()->findOrFail($ids['CAR']), ['name' => 'Old car'])],
        'done',
    ],
]);
