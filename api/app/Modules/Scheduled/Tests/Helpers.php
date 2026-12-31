<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Actions\CreateScheduledItem;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** The body of POST /scheduled-items. */
function repeating(Account $account, array $data = []): array
{
    return [
        'kind' => 'recurring_expense', 'title' => 'Rent', 'amount' => ['amount' => 500000, 'currency' => $account->currency], 'account_id' => $account->id,
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-01'],
        ...$data,
    ];
}

function repeatingItem(Workspace $workspace, Account $account, array $data = [], ?User $by = null): ScheduledItem
{
    $data = repeating($account, $data);

    return Tenants::within($workspace, fn () => app(CreateScheduledItem::class)->handle([...$data, 'amount' => Money::fromArray($data['amount'])]), as: $by ?? $workspace->owner)->refresh();
}

/** @return list<array{string, string, bool}> the day, the status and whether there is a transaction, of the first ones */
function daysOf(Workspace $workspace, ScheduledItem $item, int $first = 3): array
{
    return Tenants::within($workspace, fn () => ScheduledOccurrence::query()->where('scheduled_item_id', $item->id)->orderBy('due_on')->limit($first)->get()
        ->map(fn (ScheduledOccurrence $one) => [$one->due_on, $one->status, $one->transaction_id !== null])->all());
}

function occurrenceOf(Workspace $workspace, ScheduledItem $item, string $day): ScheduledOccurrence
{
    return Tenants::within($workspace, fn () => ScheduledOccurrence::query()->where('scheduled_item_id', $item->id)->where('due_on', $day)->sole());
}

/** What holds whatever happened, asked without any code of the app. */
function assertScheduleAddsUp(Workspace $workspace): void
{
    $off = Tenants::within($workspace, fn () => [
        // An occurrence and its transaction agree, and nothing is recorded twice.
        ...DB::select(<<<'SQL'
            select o.id, o.status, t.status as transaction from scheduled_occurrences o join transactions t on t.id = o.transaction_id
            where o.workspace_id = ? and (t.status <> case o.status when 'posted' then 'posted' else 'pending' end or t.scheduled_occurrence_id <> o.id)
            SQL, [$workspace->id]),
        ...DB::select(<<<'SQL'
            select t.id, t.status from transactions t left join scheduled_occurrences o on o.transaction_id = t.id
            where t.workspace_id = ? and t.source = 'scheduled' and t.status <> 'void' and o.id is null
            SQL, [$workspace->id]),
        // The item knows its next day, is over only when nothing is open, and is private when its account is.
        ...DB::select(<<<'SQL'
            select i.id, i.next_on, i.status from scheduled_items i join accounts a on a.id = i.account_id
            left join lateral (select min(due_on) as day from scheduled_occurrences o where o.scheduled_item_id = i.id and o.status = 'open') first on true
            where i.workspace_id = ? and i.deleted_at is null
                and (i.next_on is distinct from first.day or (i.status = 'completed') <> (first.day is null) or (i.visibility, i.owner_user_id) is distinct from (a.visibility, a.owner_user_id))
            SQL, [$workspace->id]),
    ]);
    expect(array_map(fn (object $row) => (array) $row, $off))->toBe([]);
}
