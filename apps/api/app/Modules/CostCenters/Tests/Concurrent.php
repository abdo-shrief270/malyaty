<?php

use App\Modules\Auth\Models\User;
use App\Modules\CostCenters\Actions\AnnounceDueReminders;
use App\Modules\CostCenters\Actions\CompleteAssetReminder;
use App\Modules\CostCenters\Actions\DeleteAssetLog;
use App\Modules\CostCenters\Actions\DeleteCostCenter;
use App\Modules\CostCenters\Actions\RecordAssetLog;
use App\Modules\CostCenters\Actions\SaveAssetReminder;
use App\Modules\CostCenters\Actions\SaveCostCenter;
use App\Modules\CostCenters\Actions\UpdateAssetLog;
use App\Modules\CostCenters\Events\AssetReminderDue;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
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
function performCostCenters(array $work): string
{
    [$what, $id] = $work;
    $car = fn () => CostCenter::query()->findOrFail($id);
    $last = fn () => AssetLog::query()->where('cost_center_id', $id)->orderByDesc('id')->firstOrFail();
    try {
        match ($what) {
            'read' => app(RecordAssetLog::class)->handle($car(), ['logged_on' => $work[2], 'odometer' => $work[3]]),
            'pay' => app(RecordAssetLog::class)->handle($car(), ['fuel_liters' => '5', 'account_id' => $work[2], 'amount' => Money::of($work[3], 'EGP')]),
            'link' => app(RecordAssetLog::class)->handle($car(), ['fuel_liters' => '5', 'transaction_id' => $work[2]]),
            'correct' => app(UpdateAssetLog::class)->handle($last(), ['odometer' => $work[2]]),
            'unlog' => app(DeleteAssetLog::class)->handle($last(), cancelTransaction: true),
            'archive' => app(SaveCostCenter::class)->handle($car(), ['is_archived' => true]),
            'drop' => app(DeleteCostCenter::class)->handle($car()),
            'remind' => app(SaveAssetReminder::class)->handle($car(), ['title' => 'X', 'due_odometer' => 5]),
            'done' => app(CompleteAssetReminder::class)->handle(AssetReminder::query()->findOrFail($id)),
            'announce' => app(AnnounceDueReminders::class)->handle(),
            default => $answer = perform($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer ?? 'ok';
}

// Run as a process of its own, as Concurrent.php of Transactions. The last answer is how often a reminder was announced.
if (getenv('CONCURRENT_COST_CENTERS') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_COST_CENTERS'), true);
    config(['database.connections.pgsql' => $database, 'queue.default' => 'null']);
    $raised = 0;
    Event::listen(AssetReminderDue::class, function () use (&$raised): void {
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

            return array_map(performCostCenters(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performCostCenters(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode([...$answers, $raised]);
}
