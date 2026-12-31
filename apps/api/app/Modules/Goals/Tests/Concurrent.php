<?php

use App\Modules\Auth\Models\User;
use App\Modules\Goals\Actions\AddContribution;
use App\Modules\Goals\Actions\DeleteGoal;
use App\Modules\Goals\Actions\RemoveContribution;
use App\Modules\Goals\Actions\SaveGoal;
use App\Modules\Goals\Events\GoalReached;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// What Transactions does at the same time. It starts nothing by itself: that takes its own CONCURRENT_WORK.
require_once __DIR__.'/../../Transactions/Tests/Concurrent.php';

/**
 * Work for ConcurrencyTest: [what, id, ...arguments], and that of Transactions.
 *
 * @param  list<mixed>  $work
 */
function performGoals(array $work): string
{
    [$what, $id] = $work;
    $goal = fn () => Goal::query()->findOrFail($id);
    try {
        match ($what) {
            'put' => app(AddContribution::class)->handle($goal(), ['amount' => Money::of($work[2], 'EGP'), 'transaction_id' => $work[3] ?? null]),
            'take' => app(RemoveContribution::class)->handle(GoalContribution::query()->orderBy('id')->where('goal_id', $id)->firstOrFail()),
            'target' => app(SaveGoal::class)->handle($goal(), ['target' => Money::of($work[2], 'EGP')]),
            'keep' => app(SaveGoal::class)->handle($goal(), ['account_id' => $work[2]]),
            'drop' => app(DeleteGoal::class)->handle($goal()),
            default => $answer = perform($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer ?? 'ok';
}

// Run as a process of its own, as Concurrent.php of Transactions. The last answer is how often a goal was reached.
if (getenv('CONCURRENT_GOALS') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_GOALS'), true);
    config(['database.connections.pgsql' => $database, 'queue.default' => 'null']);
    $raised = 0;
    Event::listen(GoalReached::class, function () use (&$raised): void {
        $raised++;
    });

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        // The policies ask about them.
        Auth::setUser(User::query()->findOrFail($userId));
        if ($pause === 0) {
            echo 'started';

            return array_map(performGoals(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performGoals(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode([...$answers, $raised]);
}
