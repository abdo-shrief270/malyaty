/// Arabic: simple Modern Standard Arabic, second person. `strings_en.dart` holds the same keys; a test checks it.
const Map<String, String> currencyAr = {
  // The rates of a day
  'rates.title': 'أسعار الصرف',
  'rates.today': 'اليوم، {date}',
  'rates.day_help': 'اضغط لاختيار يوم آخر.',
  'rates.show_today': 'اعرض أسعار اليوم',
  'rates.search': 'ابحث عن عملة',
  'rates.others': 'عملات أخرى',
  'rates.empty': 'لا توجد أسعار معروفة لهذا اليوم.',
  'rates.read_only': 'دورك يسمح لك برؤية الأسعار، لا بتحديد سعر خاص بك.',
  'rates.line': '{one} = {price}',
  'rates.line_about': '{one} ≈ {price}',

  // Where a rate comes from
  'rates.from_feed': 'السعر اليومي · {date}',
  'rates.older': 'آخر سعر قبل هذا اليوم: {date}',
  'rates.yours': 'سعرك لهذا اليوم',
  'rates.published_by': 'المصدر: {provider}',
  'rates.none': 'لا يوجد سعر معروف لهذه العملة في هذا اليوم.',

  // The workspace's own rate
  'rates.set': 'حدّد سعرك',
  'rates.change_yours': 'غيّر سعرك',
  'rates.question': 'كم يساوي {one} بعملة {currency}؟',
  'rates.turn': 'أدخل سعر {one} بدلًا من ذلك',
  'rates.preview': 'هذا يعني',
  'rates.far': 'هذا بعيد عن السعر أعلاه. راجع الرقم وأي عملة تأتي أولًا.',
  'rates.day_only': 'يُحسب ليوم {date} فقط. المعاملات المحفوظة تبقى بسعرها.',
  'rates.saved': 'تم حفظ سعرك ليوم {date}.',
  'rates.remove': 'أزل سعرك',
  'rates.remove_title': 'إزالة سعرك؟',
  'rates.remove_confirm': 'يعود السعر اليومي ليوم {date}. المعاملات المحفوظة تبقى بسعرها.',
  'rates.removed': 'تمت إزالة سعرك.',
  'rates.removed_already': 'تمت إزالة سعرك لهذا اليوم من قبل.',
  'rates.error_zero': 'يجب أن يكون السعر أكبر من صفر.',
  'rates.error_decimals': 'لا تكتب أكثر من 8 أرقام بعد الفاصلة.',
  'rates.error_large': 'هذا السعر أكبر من المسموح.',

  // The module is off
  'rates.off': 'أسعار الصرف غير مفعّلة في مساحة العمل هذه. هي جزء من ميزة «{module}».',
  'rates.off_ask': 'اطلب من مالك مساحة العمل، أو ممن يدير مزاياها، أن يفعّلها.',
  'rates.off_manage': 'يمكنك تفعيلها من «المزايا».',

  // The parts for forms
  'rates.pick_currency': 'اختر العملة',
  'amount.reads_as': 'يعني: {number}',
  'amount.read_other': 'أقصد {number}',
  'amount.number': 'اكتب رقمًا، مثل 1250.50.',
  'amount.decimals': 'أقصى عدد للأرقام بعد الفاصلة مع {currency}: {count}.',
  'amount.no_decimals': 'المبالغ بعملة {currency} بلا أرقام بعد الفاصلة. اكتب رقمًا صحيحًا.',
  'amount.too_large': 'هذا المبلغ أكبر من المسموح.',
  'amount.change_currency': 'اختر عملة أخرى',

  // What the activity log says was done
  'activity.action.exchange_rate.overridden': 'حدّد سعر صرف',
  'activity.action.exchange_rate.override_removed': 'أزال سعر صرف',
};
