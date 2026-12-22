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
        ],
        'workspace' => [
            'plan_changed' => 'تغيير الباقة',
            'module_enabled' => 'تشغيل وحدة',
            'module_disabled' => 'إيقاف وحدة',
            'closed' => 'إغلاق مساحة عمل',
            'restored' => 'استعادة مساحة عمل',
        ],
        'plan' => [
            'created' => 'إنشاء باقة',
            'updated' => 'تعديل باقة',
            'deleted' => 'حذف باقة',
        ],
        'impersonation' => [
            'started' => 'بدء الدخول بصفة مستخدم',
            'stopped' => 'إنهاء الدخول بصفة مستخدم',
        ],
    ],
];
