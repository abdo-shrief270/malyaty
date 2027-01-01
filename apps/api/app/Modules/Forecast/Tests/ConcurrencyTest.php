<?php

use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/Concurrent.php';

// A real process with a real connection, as in ConcurrencyTest of Transactions.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($this->workspace, 'forecast', 'planning', 'calendar');
    $this->do = fn (string $what): string => Tenants::within($this->workspace, fn () => performAhead($what), as: $this->workspace->owner);
    /** What the other one answers and what this one does, which begins while the other has not ended. */
    $this->both = function (string $first, string $second): array {
        $other = Process::timeout(60)->env(['CONCURRENT_AHEAD' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->workspace->owner_id, $first])])->start([PHP_BINARY, __DIR__.'/Concurrent.php']);
        $other->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');
        $mine = ($this->do)($second);
        $result = $other->wait();
        expect($result->errorOutput())->toBe('');

        return [str_replace('started', '', $result->output()), $mine];
    };
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('gives the last place to one of two', function (string $what, string $table, int $most, string $refusal) {
    for ($i = 1; $i < $most; $i++) {
        expect(($this->do)($what))->toBe('ok');
    }
    expect(($this->both)($what, $what))->toBe(['"ok"', $refusal])->and(DB::table($table)->where('workspace_id', $this->workspace->id)->count())->toBe($most);
})->with([['scenario', 'forecast_scenarios', 20, 'scenario_limit_reached'], ['feed', 'calendar_feeds', 10, 'feed_limit_reached']]);

it('keeps one row of settings when two save them for the first time', function () {
    expect(($this->both)('minimum', 'full'))->toBe(['"ok"', 'ok'])
        ->and(DB::table('forecast_settings')->where('workspace_id', $this->workspace->id)->pluck('card_payment')->all())->toBe(['full'])
        ->and(DB::table('activity_log')->where('workspace_id', $this->workspace->id)->where('action', 'forecast_settings.updated')->count())->toBe(2);
});
