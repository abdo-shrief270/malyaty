<?php

return [
    'titles' => [
        'expense' => 'مصروف', 'income' => 'دخل', 'transfer' => 'تحويل',
        'change_expense' => 'تعديل هذا المصروف', 'change_income' => 'تعديل هذا الدخل', 'change_transfer' => 'تعديل هذا التحويل',
        'remove_expense' => 'إلغاء هذا المصروف؟', 'remove_income' => 'إلغاء هذا الدخل؟', 'remove_transfer' => 'إلغاء هذا التحويل؟',
        'new_account' => 'حساب جديد', 'change_account' => 'تعديل هذا الحساب', 'correct_balance' => 'تصحيح الرصيد',
        'new_category' => 'تصنيف جديد', 'change_category' => 'تعديل هذا التصنيف',
        'new_contact' => 'جهة اتصال جديدة', 'change_contact' => 'تعديل جهة الاتصال',
        'receivable' => 'مستحق لك', 'payable' => 'مستحق عليك', 'change_receivable' => 'تعديل المستحق لك', 'change_payable' => 'تعديل المستحق عليك',
        'payment_received' => 'دفعة وصلت', 'payment_made' => 'دفعة دفعتها',
        'delete_account' => 'حذف هذا الحساب؟', 'delete_category' => 'حذف هذا التصنيف؟', 'delete_contact' => 'حذف جهة الاتصال؟', 'delete_due' => 'حذف هذا المستحق؟',
        'feature_on' => 'تفعيل', 'feature_off' => 'إيقاف',
        'settings' => 'تعديل الإعدادات',
    ],
    'labels' => [
        'from' => 'من', 'into' => 'إلى', 'to' => 'إلى', 'received' => 'يصل', 'category' => 'التصنيف', 'contact' => 'مع', 'for' => 'مقابل', 'what' => 'البيان',
        'date' => 'التاريخ', 'due_on' => 'موعد الاستحقاق', 'amount' => 'المبلغ', 'account' => 'الحساب', 'balance' => 'الرصيد', 'still_owed' => 'المتبقي',
        'name' => 'الاسم', 'type' => 'النوع', 'institution' => 'البنك أو الشركة', 'include_in_safe_to_spend' => 'يُحسب ضمن المتاح للصرف', 'archived' => 'مؤرشف',
        'kind' => 'النوع', 'under' => 'تحت', 'reason' => 'السبب', 'roles' => 'الصفة', 'phone' => 'الهاتف', 'email' => 'البريد الإلكتروني', 'notes' => 'ملاحظات',
        'direction' => 'على من', 'cancelled' => 'ملغى', 'visibility' => 'من يراه', 'status' => 'الحالة', 'feature' => 'الميزة',
        'persona' => 'الاستخدام', 'country' => 'البلد', 'timezone' => 'المنطقة الزمنية', 'locale' => 'اللغة',
    ],
    'notes' => [
        'stays_cancelled' => 'يبقى في قائمتك، وعليه علامة ملغى.',
        'gone' => 'يُحذف نهائيًا.',
    ],
    'choices' => [
        'type' => ['cash' => 'نقدًا', 'bank' => 'حساب بنكي', 'wallet' => 'محفظة الهاتف', 'credit_card' => 'بطاقة ائتمان', 'custody' => 'عهدة'],
        'kind' => ['expense' => 'مصروف', 'income' => 'دخل'],
        'roles' => ['client' => 'عميل', 'vendor' => 'مورّد', 'employee' => 'موظف', 'person' => 'شخص'],
        'direction' => ['receivable' => 'مستحق لك', 'payable' => 'مستحق عليك'],
        'archived' => ['yes' => 'نعم', 'no' => 'لا'],
        'cancelled' => ['yes' => 'نعم', 'no' => 'لا'],
        'include_in_safe_to_spend' => ['yes' => 'نعم', 'no' => 'لا'],
        'visibility' => ['private' => 'أنت فقط'],
        'status' => ['draft' => 'مسودة', 'pending' => 'في انتظار الموافقة'],
        'persona' => ['essentials' => 'أموالي الشخصية', 'freelancer' => 'عمل حر', 'business' => 'شركتي'],
        'locale' => ['ar' => 'العربية', 'en' => 'الإنجليزية'],
    ],
];
