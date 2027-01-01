<?php

return [
    'yes' => 'نعم',
    'no' => 'لا',
    'readme' => "هذه نسخة من بياناتك في :app بتاريخ :date.\n\nالملفات profile.csv وdevices.csv وworkspaces.csv تخصك أنت. وما كتبته إلينا والأفكار التي صوّتَّ لها في feedback.csv وfeedback_votes.csv إن وُجدت. ولكل مساحة عمل مجلد: مجلد المساحة التي تملكها فيه كل ما تراه فيها، ومجلد مساحة غيرك فيه ما سجلته أنت فقط.\n\nتُفتح الجداول في Excel أو Google Sheets أو Numbers. المعاملة المقسّمة على عدة تصنيفات لها صف لكل تصنيف بالمعرّف نفسه. والملفات التي أرفقتها في مجلد \"files\".\n",
    'columns' => [
        'account' => 'الحساب', 'amount' => 'المبلغ', 'app_balance' => 'الرصيد في التطبيق', 'archived' => 'مؤرشف', 'balance' => 'الرصيد الآن',
        'base_amount' => 'المبلغ بالعملة الأساسية', 'base_currency' => 'العملة الأساسية', 'category' => 'التصنيف', 'client' => 'عميل',
        'contact' => 'جهة الاتصال', 'currency' => 'العملة', 'date' => 'التاريخ', 'description' => 'الوصف', 'difference' => 'الفرق',
        'direction' => 'الاتجاه', 'display_currency' => 'عملة العرض', 'due_id' => 'معرّف المبلغ المستحق', 'due_on' => 'تاريخ الاستحقاق', 'email' => 'البريد الإلكتروني',
        'employee' => 'موظف', 'file' => 'الملف', 'folder' => 'المجلد', 'id' => 'المعرّف', 'institution' => 'البنك أو الشركة', 'joined_at' => 'تاريخ الانضمام',
        'kind' => 'النوع', 'last_four' => 'آخر أربعة أرقام', 'last_seen_at' => 'آخر ظهور', 'locale' => 'اللغة', 'name' => 'الاسم', 'note' => 'ملاحظة',
        'notes' => 'ملاحظات', 'opening_balance' => 'الرصيد الافتتاحي', 'opening_on' => 'تاريخ الافتتاح', 'owner' => 'ملكك', 'parent' => 'تحت',
        'person' => 'شخص', 'phone' => 'الهاتف', 'platform' => 'المنصة', 'private' => 'خاص', 'record' => 'مرفق بـ', 'record_id' => 'معرّف السجل',
        'recorded_at' => 'وقت التسجيل', 'recorded_by' => 'سجّلها', 'registered_at' => 'وقت إنشاء الحساب', 'role' => 'الدور', 'settled' => 'المسدد',
        'signed_out_at' => 'وقت تسجيل الخروج', 'statement_balance' => 'الرصيد في الكشف', 'status' => 'الحالة', 'tags' => 'الوسوم',
        'terms_accepted_at' => 'وقت الموافقة على الشروط', 'terms_version' => 'نسخة الشروط', 'timezone' => 'المنطقة الزمنية', 'title' => 'العنوان',
        'transaction_id' => 'معرّف المعاملة', 'transfer_id' => 'معرّف التحويل', 'text' => 'النص', 'type' => 'النوع', 'uploaded_at' => 'وقت الرفع', 'vendor' => 'مورّد',
        'void_reason' => 'سبب الإلغاء', 'frequency' => 'التكرار', 'interval' => 'كل', 'starts_on' => 'أول يوم', 'ends_on' => 'آخر يوم',
        'total_occurrences' => 'عدد المرات', 'next_on' => 'المرة القادمة', 'posting_mode' => 'طريقة التسجيل',
        'push' => 'على الأجهزة', 'email_channel' => 'بالبريد', 'days_before' => 'كم يومًا قبله',
        // Projects, invoices and time.
        'address' => 'العنوان البريدي', 'billable' => 'يدفع العميل مقابلها', 'billing_type' => 'طريقة الحساب', 'budget' => 'الميزانية', 'business_name' => 'الاسم على الفواتير',
        'contract_amount' => 'المبلغ المتفق عليه', 'discount' => 'الخصم', 'hourly_rate' => 'سعر الساعة', 'invoice_id' => 'معرّف الفاتورة',
        'issued_on' => 'تاريخ الفاتورة', 'minutes' => 'الدقائق', 'month' => 'الشهر', 'number' => 'الرقم', 'paid' => 'المدفوع', 'payment_details' => 'طريقة الدفع',
        'price' => 'السعر', 'project' => 'المشروع', 'quantity' => 'الكمية', 'subtotal' => 'المجموع',
        'tagline' => 'السطر تحت الاسم', 'total' => 'الإجمالي', 'worked_by' => 'عمل عليها',
        // Messages to us.
        'answer' => 'الرد', 'answered_at' => 'وقت الرد',
        // Shared expenses.
        'group_label' => 'المجموعة', 'own_part' => 'حصتك', 'shared_expense_id' => 'معرّف المصروف المشترك',
        // Budgets and goals.
        'counts_from' => 'يسري من', 'goal' => 'الهدف', 'percent' => 'النسبة من الدخل', 'period' => 'المدة', 'rollover' => 'يُرحّل المتبقي',
        'saved' => 'المدخر', 'target' => 'المبلغ المستهدف', 'target_on' => 'التاريخ المستهدف',
        // What is paid in parts, and credit cards.
        'annual_fee' => 'الرسوم السنوية', 'annual_fee_month' => 'شهر الرسوم السنوية', 'annual_rate' => 'الفائدة السنوية (%)', 'cash_advance_fee_percent' => 'رسوم السحب النقدي (%)',
        'due_day' => 'يوم السداد', 'fee' => 'الرسوم', 'late_fee' => 'رسوم التأخير', 'limit' => 'الحد الائتماني', 'min_payment_percent' => 'الحد الأدنى للسداد (%)',
        'monthly_interest_rate' => 'الفائدة الشهرية (%)', 'paid_before' => 'دفعات قبل التطبيق', 'points' => 'النقاط', 'rate_method' => 'طريقة حساب الفائدة',
        'reward_rate' => 'المكافأة (%)', 'reward_type' => 'نوع المكافأة', 'statement_day' => 'يوم كشف الحساب', 'turn' => 'الدور',
        // Holdings and zakat.
        'calendar' => 'التقويم', 'ended_on' => 'تاريخ الانتهاء', 'grams' => 'الوزن بالجرام', 'holding' => 'الممتلك', 'karat' => 'العيار', 'matures_on' => 'تاريخ الاستحقاق النهائي',
        'metal' => 'المعدن', 'nisab' => 'النصاب', 'nisab_basis' => 'أساس النصاب', 'payout_amount' => 'العائد الدوري', 'payout_frequency' => 'دورية العائد',
        'purchase_amount' => 'ثمن الشراء', 'purchased_on' => 'تاريخ الشراء', 'return_rate' => 'العائد السنوي بالمئة', 'zakat' => 'الزكاة (تقدير)',
        'zakat_id' => 'معرّف الزكاة', 'zakatable' => 'المال المحسوب',
        // Cars and other assets.
        'cost_center' => 'السيارة أو الأصل', 'due_odometer' => 'مستحق عند قراءة العداد', 'fuel_liters' => 'اللترات', 'full_tank' => 'خزان ممتلئ', 'last_done_on' => 'آخر مرة تم فيها',
        'model' => 'الطراز', 'odometer' => 'العداد', 'plate' => 'رقم اللوحة', 'repeat_distance' => 'يتكرر كل (كم)', 'repeat_months' => 'يتكرر كل (أشهر)',
        // Branches and departments.
        'branch' => 'الفرع', 'code' => 'الرمز', 'department' => 'القسم',
    ],
];
