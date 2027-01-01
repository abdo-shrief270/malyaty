<?php

use App\Modules\Auth\Models\User;
use App\Modules\Calendar\Actions\CreateFeed;
use App\Modules\Forecast\Actions\SaveForecastSettings;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Planning\Actions\SaveScenario;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Work for ConcurrencyTest, of the three modules that stand on the same movements. */
function performAhead(string $what): string
{
    try {
        match ($what) {
            'scenario' => app(SaveScenario::class)->handle(null, ['name' => 'X', 'adjustments' => [['type' => 'purchase', 'title' => null, 'on' => '2030-01-01', 'amount' => ['amount' => 1, 'currency' => 'EGP']]]]),
            'feed' => app(CreateFeed::class)->handle(['name' => 'X']),
            default => app(SaveForecastSettings::class)->handle(['card_payment' => $what, 'with_goals' => true]),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    }

    return 'ok';
}

// Run as a process of its own: does the work, says so, and keeps its transaction open for a while.
if (getenv('CONCURRENT_AHEAD') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $what] = json_decode((string) getenv('CONCURRENT_AHEAD'), true);
    config(['database.connections.pgsql' => $database]);

    $context = app(WorkspaceContext::class);
    echo json_encode($context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $what): string {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        Auth::setUser(User::query()->findOrFail($userId));

        return DB::transaction(function () use ($what): string {
            $answer = performAhead($what);
            echo 'started';
            usleep(500_000);

            return $answer;
        });
    }));
}
