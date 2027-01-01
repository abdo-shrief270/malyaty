<?php

return [
    // The row of the settings.
    'groups' => ['invoices' => ['name' => 'Invoices', 'description' => 'Late, or paid']],
    'late' => 'Invoice :number is late',
    // `when` is "yesterday" or "3 days ago".
    'was_due' => ':name, was due :when',
    'paid' => 'Invoice :number was paid',
    // In a list: the number and the client.
    'name' => ':number, :name',
];
