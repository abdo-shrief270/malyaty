<?php

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

/** A person of the workspace, noted by the user or by the owner. */
function contactOf(Workspace $workspace, string $name = 'Ahmed', array $data = [], ?User $by = null): Contact
{
    return Tenants::within($workspace, fn () => app(SaveContact::class)->handle(null, ['name' => $name, 'is_person' => true, ...$data]), as: $by ?? $workspace->owner);
}

/** Every due is settled by its posted payments and nothing else, counted again without any code of the app. */
function assertDuesAddUp(Workspace $workspace): void
{
    $off = Tenants::within($workspace, fn () => DB::select(<<<'SQL'
        with paid as (
            select d.id, coalesce(sum(p.amount) filter (where t.status = 'posted'), 0) as posted, coalesce(sum(p.amount) filter (where t.status <> 'void'), 0) as standing,
                count(*) filter (where t.status <> 'void') as payments,
                count(*) filter (where t.deleted_at is not null or p.currency <> d.currency or t.direction <> case d.direction when 'receivable' then 'in' else 'out' end or t.contact_id <> d.contact_id) as wrong
            from dues d left join due_payments p on p.due_id = d.id left join transactions t on t.id = p.transaction_id
            where d.workspace_id = ?
            group by d.id
        )
        select d.id, d.amount, d.settled_amount, d.status, d.deleted_at, paid.* from dues d join paid on paid.id = d.id
        where d.settled_amount <> paid.posted or paid.standing > d.amount or (paid.payments > 0 and (d.deleted_at is not null or d.status = 'cancelled' or paid.wrong > 0))
            or (d.status <> 'cancelled' and d.status <> case when paid.posted = 0 then 'open' when paid.posted < d.amount then 'partial' else 'settled' end)
        SQL, [$workspace->id]));
    expect(array_map(fn (object $row) => (array) $row, $off))->toBe([]);

    // No transaction pays more than it is.
    $over = Tenants::within($workspace, fn () => DB::select(<<<'SQL'
        select t.id from transactions t join due_payments p on p.transaction_id = t.id
        where t.workspace_id = ? group by t.id
        having (bool_and(p.currency = t.currency) and sum(p.amount) > t.amount) or (bool_or(p.currency <> t.currency) and count(*) > 1)
        SQL, [$workspace->id]));
    expect(array_column($over, 'id'))->toBe([]);
}

/** The body of POST /dues. */
function dueData(Contact|string $contact, int $amount = 50000, string $currency = 'EGP', array $data = []): array
{
    return [
        'contact_id' => $contact instanceof Contact ? $contact->id : $contact,
        'direction' => 'receivable',
        'title' => 'Dinner',
        'amount' => ['amount' => $amount, 'currency' => $currency],
        ...$data,
    ];
}
