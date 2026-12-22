<?php

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

/** A person of the workspace, noted by the user or by the owner. */
function contactOf(Workspace $workspace, string $name = 'Ahmed', array $data = [], ?User $by = null): Contact
{
    return Tenants::within($workspace, fn () => app(SaveContact::class)->handle(null, ['name' => $name, 'is_person' => true, ...$data]), as: $by ?? $workspace->owner);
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
