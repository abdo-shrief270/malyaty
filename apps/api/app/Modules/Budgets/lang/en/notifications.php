<?php

return [
    // The row of the settings.
    'groups' => ['budgets' => ['name' => 'Budgets', 'description' => 'When a limit is nearly or all used']],
    // `part` has the percent that was reached, `all` is for 100.
    'limit' => ['part' => ':percent% of the limit for :name is used', 'all' => 'The limit for :name is all used'],
    'cost_center' => ['part' => ':percent% of the limit for a cost center is used', 'all' => 'The limit for a cost center is all used', 'name' => 'Cost center'],
    'envelope' => ['part' => ':percent% of the envelope :name is used', 'all' => 'The envelope :name is all used'],
    'needs' => ['part' => ':percent% of the part for needs is used', 'all' => 'The part for needs is all used', 'name' => 'Needs'],
    'wants' => ['part' => ':percent% of the part for wants is used', 'all' => 'The part for wants is all used', 'name' => 'Wants'],
    'savings' => ['part' => 'Savings reached :percent% of their part', 'all' => 'Savings reached all of their part', 'name' => 'Savings'],
    // The second line, which says what the amount beside it is.
    'spent' => 'Spent in :month',
    'saved' => 'Saved in :month',
    'spent_days' => 'Spent from :from to :to',
];
