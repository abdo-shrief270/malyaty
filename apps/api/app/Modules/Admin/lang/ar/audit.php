<?php

// The `summary` of an audit entry: its action in words, by action key.
return [
    'actions' => [
        'super_admin' => [
            'granted' => 'منح صفة المشرف العام',
            'revoked' => 'سحب صفة المشرف العام',
        ],
        'user' => [
            'signed_out_everywhere' => 'تسجيل خروج المستخدم من كل مكان',
            'device_revoked' => 'تسجيل خروج جهاز',
            'suspended' => 'إيقاف مستخدم',
            'restored' => 'إعادة تفعيل مستخدم',
            'note_changed' => 'تغيّرت ملاحظة الدعم',
        ],
        'workspace' => [
            'plan_changed' => 'تغيير الباقة',
            'module_enabled' => 'تفعيل ميزة',
            'module_disabled' => 'إيقاف ميزة',
            'closed' => 'إغلاق مساحة عمل',
            'restored' => 'إعادة فتح مساحة عمل',
            'allowance_given' => 'أُعطيت مساحة العمل أكثر من باقتها',
            'allowance_removed' => 'سُحبت الزيادة عن الباقة',
        ],
        'plan' => [
            'created' => 'إنشاء باقة',
            'updated' => 'تعديل باقة',
            'deleted' => 'حذف باقة',
        ],
        'impersonation' => [
            'started' => 'بدء الدخول بحساب مستخدم',
            'stopped' => 'إنهاء الدخول بحساب مستخدم',
        ],
        'module' => [
            'paused' => 'أُوقفت ميزة عند الجميع',
            'resumed' => 'أُعيد تشغيل ميزة',
        ],
        'feedback' => [
            'updated' => 'تغيّرت رسالة من مستخدم',
            'answered' => 'رُدّ على رسالة من مستخدم',
        ],
        'ai' => [
            'settings_changed' => 'تغيّرت إعدادات Claude',
        ],
        'announcement' => [
            'created' => 'أُنشئ إعلان',
            'updated' => 'تغيّر إعلان',
            'deleted' => 'حُذف إعلان',
        ],
        'system' => [
            'task_retried' => 'أُعيدت محاولة مهمة فاشلة',
            'task_removed' => 'حُذفت مهمة فاشلة',
        ],
    ],
];
