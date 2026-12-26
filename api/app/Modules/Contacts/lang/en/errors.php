<?php

return [
    'name_not_visible' => 'The name needs at least one character that can be seen.',
    'role_missing' => 'Choose at least one: client, vendor, employee or person.',
    'phone_invalid' => 'Enter a phone number of 3 digits or more. It can have spaces and signs such as + and - in it.',
    'linked_user_unknown' => 'This user is not an active member of this workspace.',
    'linked_user_taken' => 'Another contact is linked to this member already.',
    'contact_unknown' => 'This contact does not exist in this workspace.',
    'contact_is_archived' => 'This contact is archived. Restore it first, or choose another one.',
    'contact_in_use' => 'This contact has amounts owed or other records. Archive it instead: its records stay.',
    'amount_out_of_range' => 'The amount must be more than zero, and it cannot be this large.',
    'amount_below_settled' => 'The amount cannot be less than what has been paid of it.',
    'due_has_payments' => 'Something has been paid of this amount. Its contact, direction and currency are fixed, and it cannot be cancelled or deleted.',
    'due_has_origin' => 'This amount comes from another record. Change it there.',
    'due_cancelled' => 'This amount is cancelled, so nothing can be paid of it.',
    'due_over_settled' => 'This is more than what is still owed.',
    'due_currency_mismatch' => 'The payment must be in the currency of the amount owed (:currency).',
];
