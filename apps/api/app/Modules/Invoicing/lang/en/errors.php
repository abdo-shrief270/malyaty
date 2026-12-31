<?php

return [
    'invoice_not_draft' => 'This invoice is issued, so it stays as it is. Cancel it and write a new one instead.',
    'invoice_is_draft' => 'This invoice is still a draft.',
    'invoice_is_void' => 'This invoice is cancelled.',
    'invoice_total_zero' => 'There is nothing to pay on this invoice yet.',
    'work_already_invoiced' => 'A milestone or some of this time is on another invoice already.',

    'project_unknown' => 'This project does not exist in this workspace.',
    'comes_from_project' => 'This comes from the project. Leave it out, or take the project off.',
    'client_needed' => 'Choose a project or a client.',
    'items_needed' => 'Send the items again: they belong to the project and currency from before.',
    'other_currency' => 'Enter this amount in the currency of the invoice.',
    'discount_too_large' => 'The discount cannot be more than the items come to.',
    'amount_too_large' => 'The amount cannot be this large.',
    'due_before_issued' => 'The day to pay by cannot be before the day of the invoice.',
    'number_taken' => 'Another invoice has this number.',
    'two_lines' => 'Write one or two lines.',
    'quantity_invalid' => 'Enter a number above zero with at most two decimals.',

    'price_needed' => 'Enter a price.',
    'one_kind_of_work' => 'A line is for a milestone or for time, not for both.',
    'work_needs_project' => 'Choose the project first.',
    'milestone_unknown' => 'This milestone does not exist in this project.',
    'time_unknown' => 'Some of this time is not in this project, or the client does not pay for it.',
    'work_twice' => 'This is on another line already.',

    'to_needed' => 'This client has no email address. Enter one.',
    'email_not_verified' => 'Confirm your email address first, then send the invoice.',
    'logo_invalid' => 'Choose a PNG or JPEG picture of at most 1 MB and 2000 pixels a side.',
];
