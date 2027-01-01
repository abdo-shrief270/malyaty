<?php

use App\Modules\Assistant\Actions\PrepareAction;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Toolbox;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Forecast\Actions\SaveForecastSettings;
use App\Modules\Planning\Actions\SaveScenario;
use App\Modules\Planning\Models\Scenario;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/WorkHelpers.php';

// As in CardConcurrencyTest: the card is approved in another process, which sees only what is committed.
beforeEach(function () {
    DB::rollBack();
    chatting($this);
    Features::enable($this->workspace, 'planning');
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

/** Another card of the same member, tried and taken back inside a transaction that is still open. */
function preparingAhead(string $tool, array $input): Closure
{
    return fn (object $owner, object $workspace) => app(PrepareAction::class)->handle(app(Toolbox::class)->writer($tool), $input, InnerApi::for($owner, $workspace));
}

function buying(string $name): array
{
    return ['name' => $name, 'changes' => [['type' => 'purchase', 'title' => $name, 'amount' => '10', 'on' => now()->addMonth()->toDateString()]]];
}

it('waits for who is at the same, and both are kept or the card says why not', function (string $tool, array $card, Closure $hold, Closure $then, string $answer, Closure $isRight) {
    $action = proposed($this, $tool, $card);

    DB::beginTransaction();
    $process = Tenants::within($this->workspace, function () use ($hold, $then, $action) {
        $hold($this->owner, $this->workspace);
        $process = Process::timeout(60)->env(['CONCURRENT_CONFIRM' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $action['id']])])
            ->start([PHP_BINARY, __DIR__.'/ConcurrentConfirm.php']);
        $isWaiting = fn (): bool => DB::scalar('select exists (select 1 from pg_locks where not granted and pg_backend_pid() = any (pg_blocking_pids(pid)))');
        while (! $isWaiting() && $process->running()) {
            $process->ensureNotTimedOut();
            usleep(20_000);
        }
        expect($process->running())->toBeTrue($process->output().$process->errorOutput());
        $then($this->owner, $this->workspace);

        return $process;
    }, as: $this->owner);
    DB::commit();

    $result = $process->wait();
    expect($result->errorOutput())->toBe('')->and($result->output())->toBe($answer)->and($isRight($this))->toBeTrue();
})->with([
    'a scenario while another card of one is prepared' => [
        'save_scenario', buying('Laptop'),
        // The place for a new one is taken until this transaction ends.
        fn (object $owner) => app(SaveScenario::class)->handle(null, ['name' => 'Phone', 'adjustments' => [['type' => 'purchase', 'title' => null, 'on' => '2027-01-01', 'amount' => egp(5)]]]),
        preparingAhead('save_scenario', buying('Trip')),
        'done',
        fn (object $test): bool => array_column(read($test, 'scenarios'), 'name') === ['Laptop', 'Phone'],
    ],
    'the last place for a scenario' => [
        'save_scenario', buying('Laptop'),
        function (object $owner): void {
            foreach (range(1, Scenario::MAX) as $number) {
                app(SaveScenario::class)->handle(null, ['name' => "Try {$number}", 'adjustments' => [['type' => 'purchase', 'title' => null, 'on' => '2027-01-01', 'amount' => egp(5)]]]);
            }
        },
        fn () => null,
        'assistant_action_failed',
        fn (object $test): bool => count(read($test, 'scenarios')) === Scenario::MAX,
    ],
    // Nobody has saved these yet, so both make the row. The card names both values, and they are what is saved.
    'what counts, for the first time' => [
        'change_settings', ['goals_count' => true],
        fn () => app(SaveForecastSettings::class)->handle(['card_payment' => 'minimum', 'with_goals' => false]),
        preparingAhead('change_settings', ['name' => 'Studio']),
        'done',
        fn (object $test): bool => array_slice(read($test, 'forecast/settings'), 0, 2) === ['card_payment' => 'full', 'with_goals' => true],
    ],
]);
