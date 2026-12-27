<?php

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Actions\DeleteDue;
use App\Modules\Contacts\Actions\LinkDuePayment;
use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Contacts\Actions\RemoveDuePayment;
use App\Modules\Contacts\Actions\UpdateDue;
use App\Modules\Contacts\Models\Due;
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

// What Transactions does at the same time. It starts nothing by itself: that takes its own CONCURRENT_WORK.
require_once __DIR__.'/../../Transactions/Tests/Concurrent.php';

/**
 * Work for SettleConcurrencyTest, as perform() of Transactions: [what, due, ...arguments], and that one's own work, too.
 *
 * @param  list<mixed>  $work
 */
function performPayment(array $work): string
{
    [$what, $id] = $work;
    $answer = 'ok';
    $pounds = fn (int $amount) => Money::of($amount, 'EGP');
    $due = fn () => Due::query()->findOrFail($id);
    try {
        match ($what) {
            // Without an amount: all that is left, also when it is linked.
            'settle' => app(RecordDuePayment::class)->handle($due(), ['account_id' => $work[2], ...(isset($work[3]) ? ['amount' => $pounds($work[3])] : []), 'status' => $work[4] ?? 'posted']),
            'link' => app(LinkDuePayment::class)->handle($due(), $work[2], isset($work[3]) ? $pounds($work[3]) : null),
            'take_off' => app(RemoveDuePayment::class)->handle($due(), $work[2] ?? $due()->payments()->firstOrFail()->id),
            'cancel' => app(UpdateDue::class)->handle($due(), ['is_cancelled' => true]),
            'owe' => app(UpdateDue::class)->handle($due(), ['amount' => $pounds($work[2])]),
            'turn' => app(UpdateDue::class)->handle($due(), ['direction' => 'payable']),
            'forget' => app(DeleteDue::class)->handle($due()),
            default => $answer = perform($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer;
}

// Run as a process of its own, as Concurrent.php of Transactions.
if (getenv('CONCURRENT_PAYMENTS') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_PAYMENTS'), true);
    config(['database.connections.pgsql' => $database]);

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        // Bulk changes and links ask the policy themselves.
        Auth::setUser(User::query()->findOrFail($userId));
        if ($pause === 0) {
            echo 'started';

            return array_map(performPayment(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performPayment(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode($answers);
}
