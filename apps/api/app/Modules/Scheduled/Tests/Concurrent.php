<?php

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Scheduled\Actions\DeleteScheduledItem;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use App\Modules\Scheduled\Actions\RecordOccurrence;
use App\Modules\Scheduled\Actions\SettleEarly;
use App\Modules\Scheduled\Actions\SkipOccurrence;
use App\Modules\Scheduled\Actions\UpdateScheduledItem;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

// What Transactions does at the same time. It starts nothing by itself: that takes its own CONCURRENT_WORK.
require_once __DIR__.'/../../Transactions/Tests/Concurrent.php';

/**
 * Work for ConcurrencyTest: [what, id, ...arguments], and that of Transactions.
 *
 * @param  list<mixed>  $work
 */
function performScheduled(array $work): string
{
    [$what, $id] = $work;
    $day = fn () => ScheduledOccurrence::query()->with('item')->findOrFail($id);
    $item = fn () => ScheduledItem::query()->findOrFail($id);
    try {
        match ($what) {
            'record' => app(RecordOccurrence::class)->handle($day(), 'pending'),
            'confirm' => app(ConfirmOccurrence::class)->handle($day()),
            'skip' => app(SkipOccurrence::class)->handle($day()),
            'price' => app(UpdateScheduledItem::class)->handle($item(), ['amount' => Money::of($work[2], 'EGP')]),
            'settle' => app(SettleEarly::class)->handle($item()),
            'forget' => app(DeleteScheduledItem::class)->handle($item()),
            'day' => app(WorkspaceContext::class)->runAs($id, fn () => app(ProcessDueOccurrences::class)->handle()),
            default => $answer = perform($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer ?? 'ok';
}

// Run as a process of its own, as Concurrent.php of Transactions.
if (getenv('CONCURRENT_SCHEDULED') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_SCHEDULED'), true);
    config(['database.connections.pgsql' => $database, 'queue.default' => 'null']);

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        if ($pause === 0) {
            echo 'started';

            return array_map(performScheduled(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performScheduled(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode($answers);
}
