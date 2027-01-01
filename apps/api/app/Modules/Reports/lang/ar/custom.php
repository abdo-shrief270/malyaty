<?php

// التقرير الذي يكوّنه العضو، والملفات التي تُصنع منه.
return [
    'groups' => ['category' => 'التصنيف', 'month' => 'الشهر', 'contact' => 'جهة الاتصال', 'account' => 'الحساب', 'tag' => 'الوسم'],
    'none' => ['category' => 'بدون تصنيف', 'month' => '', 'contact' => 'بدون جهة اتصال', 'account' => '', 'tag' => 'بدون وسم'],
    'others' => 'أخرى',

    'handed' => [
        'loan_lent' => 'أقرضت',
        'loan_paid_back_to_me' => 'رُدّ إليك',
        'loan_borrowed' => 'اقترضت',
        'loan_paid_back_by_me' => 'رددت',
        'paid_for_others' => 'دفعت عن غيرك',
        'gameya_paid' => 'دفعت في الجمعية',
        'gameya_received' => 'قبضت من الجمعية',
    ],
    'handed_title' => 'السلف',
    'handed_note' => 'غير محسوبة في الأرقام أعلاه',

    'titles' => ['spending' => 'المصروفات حسب :group', 'income' => 'الدخل حسب :group', 'flow' => 'الداخل والخارج حسب :group'],
    'columns' => ['amount' => 'المبلغ', 'share' => 'النسبة', 'income' => 'الداخل', 'expense' => 'الخارج', 'left' => 'المتبقي'],
    'total' => 'الإجمالي',
    'overlapping' => 'ما له أكثر من وسم يظهر في أكثر من سطر، ويُحسب مرة واحدة في الإجمالي.',
    'facts' => ['from' => 'من', 'to' => 'إلى', 'account' => 'الحساب', 'contact' => 'جهة الاتصال', 'tag' => 'الوسم', 'category' => 'التصنيف'],
    'made' => 'أُنشئ في :app يوم :day',
    'sheet' => 'تقرير',
];
