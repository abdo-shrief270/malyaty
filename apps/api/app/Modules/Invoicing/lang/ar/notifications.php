<?php

return [
    // The row of the settings.
    'groups' => ['invoices' => ['name' => 'الفواتير', 'description' => 'عند التأخر أو الدفع']],
    'late' => 'الفاتورة :number متأخرة',
    // `when` is "أمس" or "منذ 3 أيام".
    'was_due' => ':name، كانت تستحق :when',
    'paid' => 'دُفعت الفاتورة :number',
    // In a list: the number and the client.
    'name' => ':number، :name',
];
