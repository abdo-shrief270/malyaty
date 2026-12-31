<?php

use App\Modules\Auth\Models\User;
use App\Modules\Invoicing\Actions\DeleteInvoice;
use App\Modules\Invoicing\Actions\IssueInvoice;
use App\Modules\Invoicing\Actions\PayInvoice;
use App\Modules\Invoicing\Actions\SaveInvoice;
use App\Modules\Invoicing\Actions\UpdateInvoiceSettings;
use App\Modules\Invoicing\Actions\VoidInvoice;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Projects\Actions\DeleteMilestone;
use App\Modules\Projects\Actions\MarkMilestoneDue;
use App\Modules\Projects\Actions\SaveMilestone;
use App\Modules\Projects\Actions\SaveProject;
use App\Modules\Projects\Actions\UndoMilestoneDue;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use App\Modules\TimeTracking\Actions\DeleteTimeEntry;
use App\Modules\TimeTracking\Actions\SaveTimeEntry;
use App\Modules\TimeTracking\Models\TimeEntry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

// What Contacts and Transactions do at the same time. It starts nothing by itself: that takes its own variable.
require_once __DIR__.'/../../Contacts/Tests/ConcurrentPayments.php';

/**
 * Work for BillingConcurrencyTest, as performPayment() of Contacts: [what, id, ...arguments], and that one's own work, too.
 *
 * @param  list<mixed>  $work
 */
function performBilling(array $work): string
{
    [$what, $id] = $work;
    $answer = 'ok';
    $invoice = fn () => Invoice::query()->findOrFail($id);
    $milestone = fn () => Milestone::query()->with('project')->findOrFail($id);
    $write = fn (array $item) => app(SaveInvoice::class)->handle(null, ['project_id' => $work[2], 'items' => [['description' => 'x', ...$item]]]);
    try {
        match ($what) {
            'issue' => app(IssueInvoice::class)->handle($invoice()),
            'cancel_invoice' => app(VoidInvoice::class)->handle($invoice()),
            'pay' => app(PayInvoice::class)->handle($invoice(), ['account_id' => $work[2]]),
            'reprice' => app(SaveInvoice::class)->handle($invoice(), ['items' => [['description' => 'x', 'unit_amount' => Money::of($work[2], 'EGP')]]]),
            'number' => app(SaveInvoice::class)->handle($invoice(), ['number' => $work[2]]),
            'delete_invoice' => app(DeleteInvoice::class)->handle($invoice()),
            'invoice_time' => $write(['time_entry_ids' => [$id], 'unit_amount' => Money::of(100, 'EGP')]),
            'invoice_milestone' => $write(['milestone_id' => $id]),
            'counter' => app(UpdateInvoiceSettings::class)->handle(['next_number' => $id]),
            'owe_milestone' => app(MarkMilestoneDue::class)->handle($milestone()->project, $milestone()),
            'undo_milestone' => app(UndoMilestoneDue::class)->handle($milestone()->project, $milestone()),
            'reprice_milestone' => app(SaveMilestone::class)->handle($milestone()->project, $milestone(), ['amount' => Money::of($work[2], 'EGP')]),
            'delete_milestone' => app(DeleteMilestone::class)->handle($milestone()->project, $milestone()),
            'other_currency' => app(SaveProject::class)->handle(Project::query()->findOrFail($id), ['currency' => 'USD']),
            'change_time' => app(SaveTimeEntry::class)->handle(TimeEntry::query()->findOrFail($id), ['minutes' => $work[2]]),
            'delete_time' => app(DeleteTimeEntry::class)->handle(TimeEntry::query()->findOrFail($id)),
            default => $answer = performPayment($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer;
}

// Run as a process of its own, as Concurrent.php of Transactions.
if (getenv('CONCURRENT_BILLING') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $userId, $pause, $pieces] = json_decode((string) getenv('CONCURRENT_BILLING'), true);
    config(['database.connections.pgsql' => $database]);

    $context = app(WorkspaceContext::class);
    $answers = $context->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($context, $userId, $pause, $pieces): array {
        $role = WorkspaceMember::query()->where('user_id', $userId)->with('role.permissions')->firstOrFail()->role;
        $context->actingAs($userId, $role->key, app(PermissionResolver::class)->for($role));
        Auth::setUser(User::query()->findOrFail($userId));
        if ($pause === 0) {
            echo 'started';

            return array_map(performBilling(...), $pieces);
        }

        return DB::transaction(function () use ($pause, $pieces): array {
            $answers = array_map(performBilling(...), $pieces);
            echo 'started';
            usleep($pause * 1000);

            return $answers;
        });
    });
    echo json_encode($answers);
}
