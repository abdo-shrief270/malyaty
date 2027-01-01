<?php

use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Kernel\Money\Money;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';

// Real processes with real connections, as in ConcurrencyTest of Transactions.
beforeEach(function () {
    DB::rollBack();
    Queue::fake();
    Carbon::setTestNow('2027-01-10 06:00:00');
    $this->workspace = Tenants::workspace(attributes: ['timezone' => 'Africa/Cairo', 'base_currency' => 'EGP']);
    $this->together = function (string $what, string $now): array {
        $at = microtime(true) + 2;
        $processes = array_map(fn () => Process::timeout(60)->env(['CONCURRENT_NOTIFICATIONS' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $now, $at, $what])])
            ->start([PHP_BINARY, __DIR__.'/Concurrent.php']), range(1, 3));
        $sum = [];
        foreach ($processes as $process) {
            $result = $process->wait();
            expect($result->errorOutput())->toBe('');
            foreach (json_decode($result->output(), true) ?? $this->fail($result->output()) as $job => $count) {
                $sum[$job] = ($sum[$job] ?? 0) + $count;
            }
        }

        return $sum;
    };
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('personal_access_tokens')->where('tokenable_id', $this->workspace->owner_id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('tells, sends and mails once, however many run at the same time', function () {
    foreach (range(1, 20) as $ignored) {
        Tenants::within($this->workspace, fn () => app(CreateDue::class)->handle([...dueData(contactOf($this->workspace)), 'amount' => Money::of(100, 'EGP'), 'due_on' => '2027-01-11']), as: $this->workspace->owner);
    }
    phoneOf($this->workspace->owner);
    setPreference($this->workspace->owner, $this->workspace, ['groups' => [['key' => 'dues', 'email' => true]]]);

    expect(($this->together)('remind', '2027-01-10 06:00:00'))->toBe(['deliver' => 20, 'push' => 0, 'mail' => 0])
        ->and(Tenants::within($this->workspace, fn () => Notification::query()->count()))->toBe(20)
        ->and(($this->together)('deliver', '2027-01-10 07:00:00'))->toBe(['deliver' => 0, 'push' => 20, 'mail' => 0])
        ->and(($this->together)('mail', '2027-01-10 07:00:00'))->toBe(['deliver' => 0, 'push' => 0, 'mail' => 1]);
});
