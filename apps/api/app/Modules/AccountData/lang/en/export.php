<?php

return [
    'yes' => 'yes',
    'no' => 'no',
    'readme' => "This is a copy of your :app data from :date.\n\nprofile.csv, devices.csv and workspaces.csv are about you. What you wrote to us and the ideas you voted for are in feedback.csv and feedback_votes.csv, if there are any. Each workspace has a folder. The one of a workspace you own holds everything you see in it. The one of somebody else's holds what you recorded there yourself.\n\nThe tables open in Excel, Google Sheets or Numbers. A transaction that is split over several categories has a row for each, with the same id. Files you attached are in the folder \"files\".\n",
    'columns' => [
        'account' => 'Account', 'amount' => 'Amount', 'app_balance' => 'Balance in the app', 'archived' => 'Archived', 'balance' => 'Balance now',
        'base_amount' => 'Amount in the main currency', 'base_currency' => 'Main currency', 'category' => 'Category', 'client' => 'Client',
        'contact' => 'Contact', 'currency' => 'Currency', 'date' => 'Date', 'description' => 'Description', 'difference' => 'Difference',
        'direction' => 'Direction', 'display_currency' => 'Display currency', 'due_id' => 'Due ID', 'due_on' => 'Due on', 'email' => 'Email',
        'employee' => 'Employee', 'file' => 'File', 'folder' => 'Folder', 'id' => 'ID', 'institution' => 'Bank or company', 'joined_at' => 'Joined on',
        'kind' => 'Kind', 'last_four' => 'Last four digits', 'last_seen_at' => 'Last seen', 'locale' => 'Language', 'name' => 'Name', 'note' => 'Note',
        'notes' => 'Notes', 'opening_balance' => 'Opening balance', 'opening_on' => 'Opened on', 'owner' => 'Yours', 'parent' => 'Under',
        'person' => 'Person', 'phone' => 'Phone', 'platform' => 'Platform', 'private' => 'Private', 'record' => 'Belongs to', 'record_id' => 'ID of the record',
        'recorded_at' => 'Recorded at', 'recorded_by' => 'Recorded by', 'registered_at' => 'Registered at', 'role' => 'Role', 'settled' => 'Settled',
        'signed_out_at' => 'Signed out at', 'statement_balance' => 'Balance on the statement', 'status' => 'Status', 'tags' => 'Tags', 'text' => 'Text',
        'terms_accepted_at' => 'Agreed to the terms at', 'terms_version' => 'Version of the terms', 'timezone' => 'Time zone', 'title' => 'Title',
        'transaction_id' => 'Transaction ID', 'transfer_id' => 'Transfer ID', 'type' => 'Type', 'uploaded_at' => 'Uploaded at', 'vendor' => 'Vendor',
        'void_reason' => 'Reason for voiding', 'frequency' => 'Repeats', 'interval' => 'Every', 'starts_on' => 'First day', 'ends_on' => 'Last day',
        'total_occurrences' => 'Number of times', 'next_on' => 'Next on', 'posting_mode' => 'Recorded',
        'push' => 'On devices', 'email_channel' => 'By email', 'days_before' => 'Days before',
        // Projects, invoices and time.
        'address' => 'Address', 'billable' => 'Billable', 'billing_type' => 'Billing', 'budget' => 'Budget', 'business_name' => 'Name on invoices',
        'contract_amount' => 'Agreed amount', 'discount' => 'Discount', 'hourly_rate' => 'Hourly rate', 'invoice_id' => 'Invoice ID',
        'issued_on' => 'Date of the invoice', 'minutes' => 'Minutes', 'month' => 'Month', 'number' => 'Number', 'paid' => 'Paid', 'payment_details' => 'How to pay',
        'price' => 'Price', 'project' => 'Project', 'quantity' => 'Quantity', 'subtotal' => 'Subtotal',
        'tagline' => 'Line under the name', 'total' => 'Total', 'worked_by' => 'Worked by',
        // Messages to us.
        'answer' => 'Answer', 'answered_at' => 'Answered at',
        // Shared expenses.
        'group_label' => 'Group', 'own_part' => 'Your part', 'shared_expense_id' => 'Shared expense ID',
        // Budgets and goals.
        'counts_from' => 'Counts from', 'goal' => 'Goal', 'percent' => 'Percent of the income', 'period' => 'Period', 'rollover' => 'Carries over',
        'saved' => 'Saved', 'target' => 'Target', 'target_on' => 'Target date',
        // What is paid in parts, and credit cards.
        'annual_fee' => 'Yearly fee', 'annual_fee_month' => 'Month of the yearly fee', 'annual_rate' => 'Interest a year (%)', 'cash_advance_fee_percent' => 'Cash advance fee (%)',
        'due_day' => 'Day to pay', 'fee' => 'Fee', 'late_fee' => 'Late fee', 'limit' => 'Limit', 'min_payment_percent' => 'Least to pay (%)',
        'monthly_interest_rate' => 'Interest a month (%)', 'paid_before' => 'Paid before the app', 'points' => 'Points', 'rate_method' => 'How interest is worked out',
        'reward_rate' => 'Reward (%)', 'reward_type' => 'Kind of reward', 'statement_day' => 'Statement day', 'turn' => 'Turn',
        // Holdings and zakat.
        'calendar' => 'Calendar', 'ended_on' => 'Ended on', 'grams' => 'Grams', 'holding' => 'Holding', 'karat' => 'Karat', 'matures_on' => 'Matures on',
        'metal' => 'Metal', 'nisab' => 'Nisab', 'nisab_basis' => 'Nisab by', 'payout_amount' => 'Payout', 'payout_frequency' => 'Pays out',
        'purchase_amount' => 'Paid for it', 'purchased_on' => 'Bought on', 'return_rate' => 'Return, percent a year', 'zakat' => 'Zakat (estimate)',
        'zakat_id' => 'Zakat ID', 'zakatable' => 'What counts',
        // Cars and other assets.
        'cost_center' => 'Car or asset', 'due_odometer' => 'Due at the odometer', 'fuel_liters' => 'Litres', 'full_tank' => 'Full tank', 'last_done_on' => 'Done last on',
        'model' => 'Model', 'odometer' => 'Odometer', 'plate' => 'Plate', 'repeat_distance' => 'Repeats every (km)', 'repeat_months' => 'Repeats every (months)',
        // Branches and departments.
        'branch' => 'Branch', 'code' => 'Code', 'department' => 'Department',
    ],
];
