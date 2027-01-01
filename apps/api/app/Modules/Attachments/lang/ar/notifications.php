<?php

return [
    // The row of the settings.
    'groups' => ['attachments' => ['name' => 'الضمانات والأوراق', 'description' => '{1}قبل انتهائها بيوم|{2}قبل انتهائها بيومين|[3,10]قبل انتهائها بـ:count أيام|[11,*]قبل انتهائها بـ:count يومًا']],
    // `when` is "اليوم", "غدًا" or "بعد 14 يومًا".
    'ends' => [
        'receipt' => 'إيصال ينتهي :when',
        'contract' => 'عقد ينتهي :when',
        'warranty' => 'ضمان ينتهي :when',
        'invoice' => 'فاتورة تنتهي :when',
        'statement' => 'كشف حساب ينتهي :when',
        'other' => 'ورقة تنتهي :when',
    ],
    'file' => ':name، :date',
];
