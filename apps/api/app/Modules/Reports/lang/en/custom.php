<?php

// The report a member puts together, and the files made of it.
return [
    'groups' => ['category' => 'Category', 'month' => 'Month', 'contact' => 'Contact', 'account' => 'Account', 'tag' => 'Tag'],
    'none' => ['category' => 'No category', 'month' => '', 'contact' => 'No contact', 'account' => '', 'tag' => 'No tag'],
    'others' => 'Others',

    // What only changed hands, by the key of its category.
    'handed' => [
        'loan_lent' => 'Lent',
        'loan_paid_back_to_me' => 'Paid back to you',
        'loan_borrowed' => 'Borrowed',
        'loan_paid_back_by_me' => 'You paid back',
        'paid_for_others' => 'Paid for others',
        'gameya_paid' => "Paid into a gam'eya",
        'gameya_received' => "Received from a gam'eya",
    ],
    'handed_title' => 'Lent and borrowed',
    'handed_note' => 'Not counted in the numbers above',

    'titles' => ['spending' => 'Spending by :group', 'income' => 'Income by :group', 'flow' => 'Money in and out by :group'],
    'columns' => ['amount' => 'Amount', 'share' => 'Share', 'income' => 'Money in', 'expense' => 'Money out', 'left' => 'Left'],
    'total' => 'Total',
    'overlapping' => 'What has several tags is in several lines, and once in the total.',
    'facts' => ['from' => 'From', 'to' => 'To', 'account' => 'Account', 'contact' => 'Contact', 'tag' => 'Tag', 'category' => 'Category'],
    'made' => 'Made with :app on :day',
    'sheet' => 'Report',
];
