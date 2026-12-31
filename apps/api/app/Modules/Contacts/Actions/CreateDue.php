<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Contacts\Support\EntryContacts;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** A member notes that money is owed, for a reason no module knows about: kind `other`. */
final class CreateDue
{
    public function __construct(private readonly EntryContacts $contacts, private readonly DueBook $dues, private readonly WorkspaceContext $context) {}

    /**
     * @param  array{contact_id: string, direction: string, title: string, amount: Money, due_on?: string|null, notes?: string|null}  $data
     */
    public function handle(array $data): Due
    {
        return DB::transaction(fn (): Due => $this->dues->add(new Due([
            ...$data,
            'contact_id' => $this->contacts->one($data['contact_id'])->id,
            'kind' => Due::OTHER,
            'created_by' => $this->context->userId(),
        ])));
    }
}
