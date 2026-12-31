<?php

// What stands on a card. `choices` are the words for fixed values, by label.
return [
    'titles' => [
        'expense' => 'Expense', 'income' => 'Income', 'transfer' => 'Transfer',
        'change_expense' => 'Change this expense', 'change_income' => 'Change this income', 'change_transfer' => 'Change this transfer',
        'remove_expense' => 'Remove this expense?', 'remove_income' => 'Remove this income?', 'remove_transfer' => 'Remove this transfer?',
        'new_account' => 'New account', 'change_account' => 'Change this account', 'correct_balance' => 'Correct the balance',
        'new_category' => 'New category', 'change_category' => 'Change this category',
        'new_contact' => 'New contact', 'change_contact' => 'Change this contact',
        'receivable' => 'Owed to you', 'payable' => 'You owe', 'change_receivable' => 'Change what is owed to you', 'change_payable' => 'Change what you owe',
        'payment_received' => 'Payment received', 'payment_made' => 'Payment made',
        'delete_account' => 'Delete this account?', 'delete_category' => 'Delete this category?', 'delete_contact' => 'Delete this contact?', 'delete_due' => 'Delete this?',
        'new_scheduled' => 'Repeats', 'change_scheduled' => 'Change what repeats', 'scheduled_paid' => 'Paid', 'scheduled_arrived' => 'Arrived', 'skip_scheduled' => 'Skip it this time',
        'delete_scheduled' => 'Stop this for good?',
        'feature_on' => 'Switch on', 'feature_off' => 'Switch off',
        'settings' => 'Change the settings',
    ],
    'labels' => [
        'from' => 'From', 'into' => 'Into', 'to' => 'To', 'received' => 'Arrives as', 'category' => 'Category', 'contact' => 'With', 'for' => 'For', 'what' => 'What',
        'date' => 'Date', 'due_on' => 'Due on', 'amount' => 'Amount', 'account' => 'Account', 'balance' => 'Balance', 'still_owed' => 'Still owed',
        'name' => 'Name', 'type' => 'Type', 'institution' => 'Bank or company', 'include_in_safe_to_spend' => 'Counts as money to spend', 'archived' => 'Put away',
        'kind' => 'Kind', 'under' => 'Under', 'roles' => 'Who they are', 'reason' => 'Why', 'phone' => 'Phone', 'email' => 'Email', 'notes' => 'Notes',
        'direction' => 'Who owes', 'cancelled' => 'Cancelled', 'visibility' => 'Who sees it', 'status' => 'Status', 'feature' => 'Feature',
        'often' => 'How often', 'starts_on' => 'First time', 'last_on' => 'Last time', 'mode' => 'On the day', 'state' => 'Now',
        'persona' => 'Used for', 'country' => 'Country', 'timezone' => 'Time zone', 'locale' => 'Language',
    ],
    'notes' => [
        'stays_cancelled' => 'It stays in your list, marked as cancelled.',
        'gone' => 'It is deleted for good.',
        'recorded_stays' => 'What was recorded until now stays.',
    ],
    'rhythm' => [
        'weekly' => 'Every week|Every :count weeks', 'monthly' => 'Every month|Every :count months', 'quarterly' => 'Every 3 months|Every :count quarters',
        'yearly' => 'Every year|Every :count years', 'custom' => 'Every day|Every :count days',
    ],
    'choices' => [
        'type' => ['cash' => 'Cash', 'bank' => 'Bank account', 'wallet' => 'Phone wallet', 'credit_card' => 'Credit card', 'custody' => 'Custody'],
        'kind' => ['expense' => 'Expense', 'income' => 'Income'],
        'roles' => ['client' => 'Client', 'vendor' => 'Vendor', 'employee' => 'Employee', 'person' => 'Person'],
        'direction' => ['receivable' => 'They owe you', 'payable' => 'You owe them'],
        'archived' => ['yes' => 'Yes', 'no' => 'No'],
        'cancelled' => ['yes' => 'Yes', 'no' => 'No'],
        'include_in_safe_to_spend' => ['yes' => 'Yes', 'no' => 'No'],
        'visibility' => ['private' => 'Only you', 'workspace' => 'Everyone who may see accounts here'],
        'status' => ['draft' => 'Draft', 'pending' => 'Waits for approval'],
        'mode' => ['auto' => 'Recorded by itself', 'confirm' => 'Asks you first'],
        'state' => ['active' => 'Active', 'paused' => 'Paused', 'completed' => 'Ended'],
        'persona' => ['essentials' => 'My own money', 'freelancer' => 'Freelance work', 'business' => 'My company'],
        'locale' => ['ar' => 'Arabic', 'en' => 'English'],
    ],
];
