<?php

return [
    // The row of the settings.
    'groups' => ['budgets' => ['name' => 'الميزانية', 'description' => 'عند اقتراب الحد أو استخدامه كله']],
    // `part` has the percent that was reached, `all` is for 100.
    'limit' => ['part' => 'استُخدم :percent% من حد :name', 'all' => 'استُخدم حد :name كله'],
    'cost_center' => ['part' => 'استُخدم :percent% من حد مركز تكلفة', 'all' => 'استُخدم حد مركز تكلفة كله', 'name' => 'مركز تكلفة'],
    'envelope' => ['part' => 'استُخدم :percent% من ظرف :name', 'all' => 'استُخدم ظرف :name كله'],
    'needs' => ['part' => 'استُخدم :percent% من نسبة الضروريات', 'all' => 'استُخدمت نسبة الضروريات كلها', 'name' => 'الضروريات'],
    'wants' => ['part' => 'استُخدم :percent% من نسبة الرغبات', 'all' => 'استُخدمت نسبة الرغبات كلها', 'name' => 'الرغبات'],
    'savings' => ['part' => 'وصل الادخار إلى :percent% من نسبته', 'all' => 'وصل الادخار إلى نسبته كاملة', 'name' => 'الادخار'],
    // The second line, which says what the amount beside it is.
    'spent' => 'المصروف في :month',
    'saved' => 'المدّخر في :month',
    'spent_days' => 'المصروف من :from إلى :to',
];
