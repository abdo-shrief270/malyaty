<?php

use App\Modules\Auth\Models\User;
use App\Modules\Holdings\Actions\DeleteHolding;
use App\Modules\Holdings\Actions\OverrideMetalPrice;
use App\Modules\Holdings\Actions\UpdateHolding;
use App\Modules\Holdings\Actions\ValueHolding;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

// What Transactions does at the same time. It starts nothing by itself: that takes its own CONCURRENT_WORK.
require_once __DIR__.'/../../Transactions/Tests/Concurrent.php';

/**
 * Work for ConcurrencyTest: [what, id, ...arguments], and that of Transactions.
 *
 * @param  list<mixed>  $work
 */
function performHoldings(array $work): string
{
    [$what, $id] = $work;
    $holding = fn () => Holding::query()->findOrFail($id);
    try {
        match ($what) {
            'value' => app(ValueHolding::class)->handle($holding(), Money::of($work[2], 'EGP')),
            'rate' => app(UpdateHolding::class)->handle($holding(), ['return_rate' => $work[2]]),
            'into' => app(UpdateHolding::class)->handle($holding(), ['payout_account_id' => $work[2]]),
            'end' => app(UpdateHolding::class)->handle($holding(), ['is_archived' => $work[2]]),
            'plan' => app(UpdateHolding::class)->handle($holding(), ['plan_payouts' => $work[2]]),
            'drop' => app(DeleteHolding::class)->handle($holding()),
            'process' => ScheduledItem::query()->orderBy('id')->pluck('id')->each(fn (string $item) => app(ProcessDueOccurrences::class)->handle($item)),
            'price' => app(OverrideMetalPrice::class)->handle('gold', 21, '2026-10-15', Money::of($work[2], 'EGP')),
            default => $answer = perform($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer ?? 'ok';
}

/** Starts a process with a connection of its own that does the pieces with a function of a file, and keeps what they locked for some milliseconds. */
function workAside(Workspace $workspace, array $pieces, int $pause = 0, string $function = 'performHoldings', string $file = __FILE__): InvokedProcess
{
    $process = Process::timeout(60)->env(['CONCURRENT_WORTH' => json_encode([config('database.connections.pgsql'), $workspace->id, $workspace->owner_id, $pause, $pieces, $function, $file, now()->toIso8601String()])])
        ->start([PHP_BINARY, __FILE__]);
    $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

    return $process;
}

/** What each piece answered. A deadlock is an error of the process and no answer. */
function answersOfAll(InvokedProcess $process): array
{
    $result = $process->wait();
    expect($result->errorOutput())->toBe('');

    return json_decode(str_replace('started', '', $result->output()), true) ?? throw new RuntimeException($result->output());
}

// Run as a process of its own, by workAside().
if (getenv('CONCURRENT_WORTH') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces, $function, $file, $now] = json_decode((string) getenv('CONCURRENT_WORTH'), true);
    require_once $file;
    Carbon::setTestNow($now);
    config(['database.connections.pgsql' => $database, 'queue.default' => 'null']);

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces, $function): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        // The policies ask about them.
        Auth::setUser(User::query()->findOrFail($userId));
        if ($pause === 0) {
            echo 'started';

            return array_map($function(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces, $function): array {
            $answers = array_map($function(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode($answers);
}
