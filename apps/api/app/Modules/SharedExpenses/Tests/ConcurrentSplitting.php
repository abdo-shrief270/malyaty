<?php

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\SharedExpenses\Actions\CreateSharedExpense;
use App\Modules\SharedExpenses\Actions\RemoveSharedExpense;
use App\Modules\SharedExpenses\Actions\UpdateSharedExpense;
use App\Modules\SharedExpenses\Models\SharedExpense;
use Illuminate\Database\Eloquent\ModelNotFoundException;

// The process and what others do at the same time.
require_once __DIR__.'/../../PeopleLedger/Tests/ConcurrentLending.php';

/**
 * Work for the tests with several connections and for the random sequences: [what, expense or split, ...arguments], and that of
 * performLending(), too. Contacts share equally with the payer, or have the amounts that are named.
 *
 * @param  list<mixed>  $work
 */
function performSplitting(array $work): string
{
    [$what, $id] = $work;
    $split = fn (): SharedExpense => SharedExpense::query()->visibleTo((string) app(WorkspaceContext::class)->userId())->findOrFail($id);
    $equal = fn (array $contacts): array => ['split_method' => 'equal', 'shares' => array_map(fn (?string $contactId) => ['contact_id' => $contactId], [null, ...$contacts])];
    try {
        match ($what) {
            'split' => app(CreateSharedExpense::class)->handle(['title' => 'Dinner', 'transaction_id' => $id, ...$equal($work[2])]),
            'dine' => app(CreateSharedExpense::class)->handle(['title' => 'Dinner', 'expense' => ['account_id' => $id, 'amount' => Money::of($work[3], 'EGP')], ...$equal($work[2])]),
            'reshare' => app(UpdateSharedExpense::class)->handle($split(), $equal($work[2])),
            // All of it on one contact.
            'burden' => app(UpdateSharedExpense::class)->handle($split(), ['split_method' => 'percent', 'shares' => [['contact_id' => $work[2], 'percent' => 10000]]]),
            'rename' => app(UpdateSharedExpense::class)->handle($split(), ['title' => $work[2], 'due_on' => '2026-05-01']),
            'unsplit' => app(RemoveSharedExpense::class)->handle($split(), $work[2] ?? false),
            default => $answer = performLending($work),
        };
    } catch (ApiException $e) {
        return $e->errorCode;
    } catch (ModelNotFoundException) {
        return 'not_found';
    }

    return $answer ?? 'ok';
}
