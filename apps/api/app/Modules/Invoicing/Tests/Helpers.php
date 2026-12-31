<?php

use App\Modules\Auth\Models\User;
use App\Modules\Invoicing\Actions\IssueInvoice;
use App\Modules\Invoicing\Actions\SaveInvoice;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../TimeTracking/Tests/Helpers.php';

/** An invoice of one item, for a project in `data` or a contact. */
function invoiceOf(Workspace $workspace, array $data = [], int $amount = 10000, bool $isIssued = false, ?User $by = null): Invoice
{
    // Who puts a milestone on it needs the right to its project.
    Auth::setUser($by ?? $workspace->owner);

    return Tenants::within($workspace, function () use ($data, $amount, $isIssued): Invoice {
        $invoice = app(SaveInvoice::class)->handle(null, ['items' => [['description' => 'Design', 'unit_amount' => Money::of($amount, $data['currency'] ?? 'EGP')]], ...$data]);

        return ($isIssued ? app(IssueInvoice::class)->handle($invoice) : $invoice)->refresh();
    }, as: $by ?? $workspace->owner);
}

/** Every invoice, milestone and due says what the rows it stands on say, counted again without any code of the app. */
function assertBillingAddsUp(Workspace $workspace): void
{
    $off = fn (string $sql): array => array_map(fn (object $row) => (array) $row, Tenants::within($workspace, fn () => DB::select($sql, [$workspace->id])));

    expect($off(<<<'SQL'
        select i.id, i.status, i.number, i.total_amount, i.subtotal_amount, d.status as due_status, d.amount as due_amount from invoices i left join dues d on d.id = i.due_id
        where i.workspace_id = ? and (
            i.subtotal_amount <> (select sum(amount) from invoice_items where invoice_id = i.id)
            or exists (select 1 from invoice_items where invoice_id = i.id and amount <> round(quantity * unit_amount))
            or (i.status = 'draft') <> (d.id is null)
            or d.amount <> i.total_amount or d.currency <> i.currency or d.contact_id <> i.contact_id or (d.id is not null and d.project_id is distinct from i.project_id) or d.due_on <> i.due_on
            or i.status <> case d.status when 'open' then 'sent' when 'partial' then 'partial' when 'settled' then 'paid' when 'cancelled' then 'void' end
            or exists (select 1 from invoice_work where invoice_id = i.id and (released_at is null) = (i.status = 'void')))
        SQL))->toBe([])
        ->and($off(<<<'SQL'
        select m.id, m.status, i.status as invoice_status, d.status as due_status from project_milestones m
            left join dues d on d.id = m.due_id
            left join invoice_work w on w.milestone_id = m.id and w.released_at is null
            left join invoices i on i.id = w.invoice_id
        where m.workspace_id = ? and m.status <> case when i.status = 'paid' then 'paid' when i.status in ('sent', 'partial') then 'invoiced'
            when d.status = 'settled' then 'paid' when d.status in ('open', 'partial') then 'due' else 'planned' end
        SQL))->toBe([]);

    // One due for each invoice, and none that nothing stands behind.
    expect($off(<<<'SQL'
        select d.id from dues d where d.workspace_id = ? and d.origin_type is not null and d.status <> 'cancelled'
            and not exists (select 1 from invoices where due_id = d.id) and not exists (select 1 from project_milestones where due_id = d.id)
        SQL))->toBe([]);
    assertDuesAddUp($workspace);
}
