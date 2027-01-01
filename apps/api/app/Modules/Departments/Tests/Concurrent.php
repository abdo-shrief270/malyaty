<?php

use App\Modules\Auth\Models\User;
use App\Modules\Branches\Actions\DeleteBranch;
use App\Modules\Branches\Actions\SaveBranch;
use App\Modules\Branches\Actions\SetBranchAccounts;
use App\Modules\Branches\Models\Branch;
use App\Modules\Departments\Actions\DeleteDepartment;
use App\Modules\Departments\Actions\SaveDepartment;
use App\Modules\Departments\Models\Department;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use App\Modules\Transactions\Actions\CreateTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

// What Transactions does at the same time. It starts nothing by itself: that takes its own CONCURRENT_WORK.
require_once __DIR__.'/../../Transactions/Tests/Concurrent.php';

/**
 * Work for ConcurrencyTest: [what, id, ...arguments], and that of Transactions.
 *
 * @param  list<mixed>  $work
 */
function performBusinessUnits(array $work): string
{
    [$what, $id] = $work;
    $branch = fn () => Branch::query()->findOrFail($id);
    $department = fn () => Department::query()->findOrFail($id);
    try {
        match ($what) {
            'pay' => app(CreateTransaction::class)->handle(['type' => 'expense', 'account_id' => $id, 'amount' => Money::of($work[4] ?? 5, 'EGP'), 'branch_id' => $work[2], 'lines' => [['department_id' => $work[3]]]]),
            'accounts' => app(SetBranchAccounts::class)->handle($branch(), $work[2]),
            'close' => app(SaveBranch::class)->handle($branch(), ['is_archived' => $work[2]]),
            'drop' => app(DeleteBranch::class)->handle($branch()),
            'into' => app(SaveDepartment::class)->handle($department(), ['parent_id' => $work[2]]),
            'part' => app(SaveDepartment::class)->handle(null, ['name' => 'X', 'parent_id' => $id]),
            'remove' => app(DeleteDepartment::class)->handle($department()),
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
if (getenv('CONCURRENT_BUSINESS_UNITS') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_BUSINESS_UNITS'), true);
    config(['database.connections.pgsql' => $database, 'queue.default' => 'null']);

    $context = app(WorkspaceContext::class);
    echo json_encode($context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        // The policies ask about them.
        Auth::setUser(User::query()->findOrFail($userId));
        if ($pause === 0) {
            echo 'started';

            return array_map(performBusinessUnits(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performBusinessUnits(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    }));
}
