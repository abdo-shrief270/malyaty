<?php

return [
    // The rows of the settings.
    'groups' => [
        'scheduled_soon' => ['name' => 'Before a bill or rent', 'description' => '{1}1 day before|[2,*]:count days before'],
        'scheduled_due' => ['name' => 'It is due today', 'description' => 'Rent, bills, salary'],
        'scheduled_posted' => ['name' => 'Recorded by itself', 'description' => 'What was recorded without you'],
    ],
    // `when` is "today", "tomorrow", "in 3 days" or "yesterday".
    'is_due' => ':name is due :when',
    'by_itself' => 'It is recorded by itself',
    'asks' => 'You will be asked about it that day',
    'tap' => ['inflow' => 'Tap when you have received it', 'outflow' => 'Tap when you have paid it'],
    'open' => ['inflow' => 'Open to say that you received it', 'outflow' => 'Open to say that you paid it'],
    'recorded' => ':name was recorded',
    'account' => ['inflow' => 'Into :account', 'outflow' => 'From :account'],
    'not_recorded' => ':name could not be recorded',
    'problem' => [
        'rate_missing' => 'There is no exchange rate for that day.',
        'account_archived' => 'Its account is archived.',
        'contact_archived' => 'Its contact is archived.',
        'category_archived' => 'Its category is archived.',
        'member_left' => 'The one who added it left.',
        'other' => 'Open it and record it yourself.',
    ],
];
