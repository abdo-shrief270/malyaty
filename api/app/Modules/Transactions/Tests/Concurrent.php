<?php

use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use App\Modules\Transactions\Actions\ChangeManyTransactions;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\CreateTransfer;
use App\Modules\Transactions\Actions\DeleteTransaction;
use App\Modules\Transactions\Actions\PostTransaction;
use App\Modules\Transactions\Actions\SaveTemplate;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryTransactions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Work for ConcurrencyTest: the real Actions, from the test and from other processes at the same time.
 *
 * A piece of work is [what, ...arguments]. The answer is `ok`, the error code of a refusal, or `not_found`.
 *
 * @param  list<mixed>  $work
 */
function perform(array $work): string
{
    [$what, $id] = $work;
    $pounds = fn (int $amount) => Money::of($amount, 'EGP');
    // Read as a controller does it, before the Action takes its locks.
    $transaction = fn () => Transaction::query()->visibleTo((string) app(WorkspaceContext::class)->userId())->findOrFail($id);
    try {
        match ($what) {
            'expense' => app(CreateTransaction::class)->handle(['type' => 'expense', 'account_id' => $id, 'amount' => $pounds($work[2])]),
            'transfer' => app(CreateTransfer::class)->handle(['from_account_id' => $id, 'to_account_id' => $work[2], 'amount' => $pounds($work[3])]),
            'amount' => app(UpdateTransaction::class)->handle($transaction(), ['amount' => $pounds($work[2])]),
            'account' => app(UpdateTransaction::class)->handle($transaction(), ['account_id' => $work[2]]),
            'post' => app(PostTransaction::class)->handle($transaction()),
            'void' => app(VoidTransaction::class)->handle($transaction(), 'x'),
            'delete' => app(DeleteTransaction::class)->handle($transaction()),
            'bulk' => app(ChangeManyTransactions::class)->handle($id, 'void', ['reason' => 'x']),
            'hold' => DB::transaction(fn () => app(EntryTransactions::class)->one($id)),
            'hide' => app(UpdateAccount::class)->handle(Account::query()->visibleTo((string) app(WorkspaceContext::class)->userId())->findOrFail($id), ['visibility' => 'private']),
            'share' => app(UpdateAccount::class)->handle(Account::query()->visibleTo((string) app(WorkspaceContext::class)->userId())->findOrFail($id), ['visibility' => 'workspace']),
            'template' => app(SaveTemplate::class)->handle(null, ['name' => 'x', 'is_shared' => true, 'payload' => ['type' => 'expense', 'account_id' => $id]]),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return 'ok';
}

// Run as a process of its own: does the work, one piece after the other or, with a pause, in one transaction that stays open.
if (getenv('CONCURRENT_WORK') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_WORK'), true);
    config(['database.connections.pgsql' => $database]);

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        if ($pause === 0) {
            echo 'started';

            return array_map(perform(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(perform(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode($answers);
}
