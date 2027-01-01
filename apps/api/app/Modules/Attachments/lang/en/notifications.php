<?php

return [
    // The row of the settings.
    'groups' => ['attachments' => ['name' => 'Warranties and papers', 'description' => '{1}1 day before they end|[2,*]:count days before they end']],
    // `when` is "today", "tomorrow" or "in 14 days".
    'ends' => [
        'receipt' => 'A receipt ends :when',
        'contract' => 'A contract ends :when',
        'warranty' => 'A warranty ends :when',
        'invoice' => 'An invoice ends :when',
        'statement' => 'A statement ends :when',
        'other' => 'A paper ends :when',
    ],
    'file' => ':name, :date',
];
