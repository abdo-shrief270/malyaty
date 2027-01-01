<?php

return [
    // The rows of the settings.
    'groups' => [
        'scheduled_soon' => ['name' => 'قبل موعد فاتورة أو إيجار', 'description' => '{1}قبل يوم واحد|{2}قبل يومين|[3,10]قبل :count أيام|[11,*]قبل :count يومًا'],
        'scheduled_due' => ['name' => 'عند حلول الموعد', 'description' => 'إيجار وفواتير وراتب'],
        'scheduled_posted' => ['name' => 'ما سُجّل تلقائيًا', 'description' => 'ما سجّله التطبيق بدونك'],
    ],
    // `when` is "اليوم", "غدًا", "بعد 3 أيام" or "أمس".
    'is_due' => ':name مستحق :when',
    'by_itself' => 'يُسجَّل تلقائيًا',
    'asks' => 'سنسألك عنه في ذلك اليوم',
    'tap' => ['inflow' => 'اضغط عندما تستلمه', 'outflow' => 'اضغط عندما تدفعه'],
    'open' => ['inflow' => 'افتح لتسجّل أنك استلمته', 'outflow' => 'افتح لتسجّل أنك دفعته'],
    'recorded' => 'سُجّل :name',
    'account' => ['inflow' => 'في :account', 'outflow' => 'من :account'],
    'not_recorded' => 'تعذّر تسجيل :name',
    'problem' => [
        'rate_missing' => 'لا يوجد سعر صرف لذلك اليوم.',
        'account_archived' => 'حسابه مؤرشف.',
        'contact_archived' => 'جهة الاتصال مؤرشفة.',
        'category_archived' => 'تصنيفه مؤرشف.',
        'member_left' => 'من أضافه لم يعد هنا.',
        'other' => 'افتحه وسجّله بنفسك.',
    ],
];
