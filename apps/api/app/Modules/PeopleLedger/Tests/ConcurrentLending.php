<?php

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\PeopleLedger\Actions\CancelLoan;
use App\Modules\PeopleLedger\Actions\CreateLoan;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

// What Contacts and Transactions do at the same time. Neither file starts anything by itself.
require_once __DIR__.'/../../Contacts/Tests/ConcurrentPayments.php';

/**
 * Work for ConcurrencyTest: [what, loan or contact, ...arguments], and that of performPayment(), too.
 *
 * @param  list<mixed>  $work
 */
function performLending(array $work): string
{
    try {
        match ($work[0]) {
            'lend' => app(CreateLoan::class)->handle(['direction' => 'lent', 'contact_id' => $work[1], 'account_id' => $work[2], 'amount' => Money::of($work[3], 'EGP')]),
            'call_off' => app(CancelLoan::class)->handle(Loans::query()->findOrFail($work[1])),
            default => $answer = performPayment($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer ?? 'ok';
}

/**
 * Another process that does these pieces with $perform, a function that $file has. With a pause it does them in one
 * transaction, which it keeps open for as long. Returns when it has begun, or, with a pause, when they are done.
 *
 * @param  list<list<mixed>>  $pieces
 */
function startLending(Workspace $workspace, User $as, array $pieces, int $pause = 0, string $perform = 'performLending', string $file = __FILE__): InvokedProcess
{
    $process = Process::timeout(90)->env(['CONCURRENT_LENDING' => json_encode([config('database.connections.pgsql'), $workspace->id, $as->id, $pause, $pieces, $perform, $file])])
        ->start([PHP_BINARY, __FILE__]);
    $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

    return $process;
}

/** @return list<string> */
function answersOf(InvokedProcess $process): array
{
    $result = $process->wait();
    expect($result->errorOutput())->toBe('');

    return json_decode(str_replace('started', '', $result->output()), true) ?? test()->fail($result->output());
}

// Run as a process of its own, as ConcurrentPayments.php of Contacts.
if (getenv('CONCURRENT_LENDING') !== false && ! function_exists('test')) {
    require_once __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces, $perform, $file] = json_decode((string) getenv('CONCURRENT_LENDING'), true);
    require_once $file;
    config(['database.connections.pgsql' => $database]);

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces, $perform): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        Auth::setUser(User::query()->findOrFail($userId));
        $work = fn (): array => array_map($perform, $pieces);
        if ($pause === 0) {
            echo 'started';

            return $work();
        }

        return DB::transaction(function () use ($pause, $work): array {
            $answers = $work();
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode($answers);
}
