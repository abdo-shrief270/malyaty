<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Actions\CloseStatements;
use App\Modules\CreditCards\Actions\RecordSuggestion;
use App\Modules\CreditCards\Actions\RememberPaidStatements;
use App\Modules\CreditCards\Actions\SaveCard;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// What Transactions does at the same time. It starts nothing by itself: that takes its own CONCURRENT_WORK.
require_once __DIR__.'/../../Transactions/Tests/Concurrent.php';

/**
 * Work for ConcurrencyTest: [what, id, ...arguments], and that of Transactions.
 *
 * @param  list<mixed>  $work
 */
function performCards(array $work): string
{
    [$what, $id] = $work;
    $account = fn () => Account::query()->findOrFail($id);
    try {
        match ($what) {
            'day' => app(WorkspaceContext::class)->runAs($id, fn () => app(CloseStatements::class)->handle()),
            'remember' => app(RememberPaidStatements::class)->handle($id),
            'terms' => app(SaveCard::class)->handle($account(), ['limit' => Money::of($work[2], 'EGP'), 'statement_day' => $work[3], 'due_day' => 25, 'late_fee' => Money::of(100, 'EGP')]),
            'fee' => app(RecordSuggestion::class)->handle($account(), 'late_fee', $work[2]),
            default => $answer = perform($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    }

    return $answer ?? 'ok';
}

// Run as a process of its own, as Concurrent.php of Transactions.
if (getenv('CONCURRENT_CARDS') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $now, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_CARDS'), true);
    config(['database.connections.pgsql' => $database, 'queue.default' => 'null']);
    Carbon::setTestNow($now);
    // The daily job goes on with the next card: what went wrong is heard here.
    app(ExceptionHandler::class)->reportable(function (Throwable $e): void {
        fwrite(STDERR, $e->getMessage());
    });

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        if ($pause === 0) {
            echo 'started';

            return array_map(performCards(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performCards(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode($answers);
}
