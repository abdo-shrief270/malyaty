<?php

return [
    // The row of the settings.
    'groups' => ['dues' => ['name' => 'Money owed', 'description' => 'Before the day and when it is late']],
    // `when` is "today", "tomorrow", "in 3 days" or "yesterday".
    'receivable' => ['soon' => ':name owes you, due :when', 'late' => ':name owes you, was due :when'],
    'payable' => ['soon' => 'You owe :name, due :when', 'late' => 'You owe :name, was due :when'],
];
