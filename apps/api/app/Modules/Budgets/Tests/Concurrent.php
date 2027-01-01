<?php

use App\Modules\Budgets\Actions\RaiseBudgetAlerts;
use App\Modules\Budgets\Actions\SaveBudget;
use App\Modules\Budgets\Actions\SaveCategoryLimits;
use App\Modules\Budgets\Actions\SaveEnvelopes;
use App\Modules\Budgets\Actions\SwitchBudgetMode;
use App\Modules\Budgets\Events\BudgetThresholdReached;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// What Transactions does at the same time. It starts nothing by itself: that takes its own CONCURRENT_WORK.
require_once __DIR__.'/../../Transactions/Tests/Concurrent.php';

/**
 * Work for ConcurrencyTest: [what, ...arguments], and that of Transactions.
 *
 * @param  list<mixed>  $work
 */
function performBudgets(array $work): string
{
    try {
        match ($work[0]) {
            'mode' => app(SwitchBudgetMode::class)->handle($work[1], $work[1] === 'percentage' ? ['needs' => $work[2], 'wants' => 100 - $work[2], 'savings' => 0] : null),
            'budget' => app(SaveBudget::class)->handle(null, ['scope_type' => 'category', 'scope_id' => $work[1], 'amount' => Money::of($work[2], 'EGP')]),
            'limits' => app(SaveCategoryLimits::class)->handle(array_map(fn (int $amount) => ['amount' => Money::of($amount, 'EGP')], $work[1])),
            'envelopes' => app(SaveEnvelopes::class)->handle($work[1], array_map(fn (int $amount) => ['amount' => Money::of($amount, 'EGP')], $work[2])),
            'alert' => app(RaiseBudgetAlerts::class)->handle($work[1], $work[2]),
            default => $answer = perform($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    }

    return $answer ?? 'ok';
}

// Run as a process of its own, as Concurrent.php of Transactions. The last answer is how many alerts were raised.
if (getenv('CONCURRENT_BUDGETS') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_BUDGETS'), true);
    config(['database.connections.pgsql' => $database, 'queue.default' => 'null']);
    $raised = 0;
    Event::listen(BudgetThresholdReached::class, function () use (&$raised): void {
        $raised++;
    });

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        // Nobody acts in the job that raises alerts.
        if ($userId !== null) {
            $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
            $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        }
        if ($pause === 0) {
            echo 'started';

            return array_map(performBudgets(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performBudgets(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode([...$answers, $raised]);
}
