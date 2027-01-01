<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Money\Money;
use App\Modules\SharedExpenses\Actions\CreateSharedExpense;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\TransactionLine;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../PeopleLedger/Tests/Helpers.php';

/** An expense shared equally with these contacts and the payer, as the Action makes it. */
function splitOf(Workspace $workspace, Account $account, Contact|array $contacts, int $amount = 9000, array $data = [], ?User $as = null): SharedExpense
{
    $shares = array_map(fn (Contact $contact) => ['contact_id' => $contact->id], is_array($contacts) ? $contacts : [$contacts]);

    return Tenants::within($workspace, fn () => app(CreateSharedExpense::class)->handle([
        'title' => 'Dinner', 'split_method' => 'equal', 'shares' => [['contact_id' => null], ...$shares],
        ...(isset($data['transaction_id']) ? [] : ['expense' => ['account_id' => $account->id, 'amount' => Money::of($amount, $account->currency)]]), ...$data,
    ]), as: $as ?? $workspace->owner);
}

/** The lines of an expense: [category as its key or name, minor units]. */
function linesOf(Workspace $workspace, string $transactionId): array
{
    return Tenants::within($workspace, fn () => TransactionLine::query()->with('category')->where('transaction_id', $transactionId)->orderBy('position')->get()
        ->map(fn (TransactionLine $line) => [$line->category->system_key ?? $line->category?->name, $line->amount])->all());
}

/** Every split says what its expense and its dues say, counted again without any code of the app. */
function assertSplitsAddUp(Workspace $workspace): void
{
    $off = Tenants::within($workspace, fn () => DB::select(<<<'SQL'
        with others as (select id from categories where system_key = 'paid_for_others' and workspace_id = ?),
        lines as (
            select l.transaction_id, coalesce(sum(l.amount) filter (where l.category_id is distinct from (select id from others)), 0) as own,
                coalesce(sum(l.amount) filter (where l.category_id = (select id from others)), 0) as others, sum(l.amount) as total, count(*) as lines,
                max(l.category_id) filter (where l.category_id is distinct from (select id from others)) as category_id
            from transaction_lines l group by l.transaction_id
        ), shares as (
            select s.shared_expense_id, sum(s.amount) as total, coalesce(sum(s.amount) filter (where s.contact_id is null), 0) as own,
                count(*) filter (where s.contact_id is not null and (d.id is null or d.contact_id <> s.contact_id or d.amount <> s.amount or d.status = 'cancelled' or d.kind <> 'shared_expense'
                    or d.origin_type <> 'shared_expense' or d.origin_id <> s.shared_expense_id or d.title <> e.title or d.due_on is distinct from e.due_on or d.currency <> t.currency)) as wrong
            from shared_expense_shares s join shared_expenses e on e.id = s.shared_expense_id join transactions t on t.id = e.transaction_id left join dues d on d.id = s.due_id
            group by s.shared_expense_id
        )
        select e.id from shared_expenses e join transactions t on t.id = e.transaction_id join lines on lines.transaction_id = t.id join shares on shares.shared_expense_id = e.id
        where e.workspace_id = ? and (t.status <> 'posted' or shares.wrong > 0 or shares.total <> t.amount or lines.total <> t.amount or shares.own <> e.own_amount
            or lines.own <> e.own_amount or lines.lines > 2 or (e.own_amount > 0 and lines.category_id is distinct from e.category_id))
        union all
        select d.id from dues d where d.workspace_id = ? and d.kind = 'shared_expense' and d.status <> 'cancelled' and not exists (select 1 from shared_expense_shares s where s.due_id = d.id)
        union all
        select l.transaction_id from transaction_lines l join others on others.id = l.category_id join transactions t on t.id = l.transaction_id
        where t.status <> 'void' and not exists (select 1 from shared_expenses e where e.transaction_id = l.transaction_id)
        SQL, [$workspace->id, $workspace->id, $workspace->id]));
    expect(array_column($off, 'id'))->toBe([]);
}
