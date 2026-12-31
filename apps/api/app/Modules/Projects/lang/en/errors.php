<?php

return [
    'project_unknown' => 'This project does not exist in this workspace.',
    'project_in_use' => 'There are transactions, amounts owed, invoices or time on this project. Mark it as done or cancelled instead: its records stay.',
    'project_is_billed' => 'Something of this project is billed already, so its client and currency stay as they are.',
    'ends_before_start' => 'The project cannot end before it starts.',
    'other_currency' => 'Enter this amount in the currency of the project.',
    'rate_needed' => 'Enter the price of an hour.',
    'hourly_has_no_price' => 'A project by the hour has no fixed price.',
    'amount_out_of_range' => 'The amount must be more than zero, and it cannot be this large.',
    'milestone_not_planned' => 'The client owes this milestone already, or it is on an invoice.',
    'milestone_not_due' => 'The client does not owe this milestone by itself.',
    'milestone_is_fixed' => 'This milestone is billed or on an invoice, so it stays as it is.',
    'milestone_on_invoice' => 'This milestone is on a draft invoice, so its amount stays. Take it off that invoice first.',
    'milestone_has_payments' => 'Something of this milestone is paid already, or a payment is waiting. It cannot go on an invoice.',
];
