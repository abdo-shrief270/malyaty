<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;

/** Money that is expected to come in or go out on a day, because a due says so. Made by UpcomingDues. */
final readonly class DueMovement
{
    /**
     * @param  Money  $amount  what nobody has paid or recorded a payment for, in the currency of the due: positive when it comes in, negative when it goes out
     */
    public function __construct(
        public string $dueId,
        public string $on,
        public Money $amount,
        public string $direction,
        public string $kind,
        public string $title,
        public string $contactId,
        public string $contactName,
    ) {}

    public static function of(Due $due, string $on): self
    {
        $amount = $due->unpaid();

        return new self(
            dueId: $due->id,
            on: $on,
            amount: $due->direction === Due::RECEIVABLE ? $amount : $amount->negated(),
            direction: $due->direction,
            kind: $due->kind,
            title: $due->title,
            contactId: $due->contact_id,
            contactName: $due->contact->name,
        );
    }
}
