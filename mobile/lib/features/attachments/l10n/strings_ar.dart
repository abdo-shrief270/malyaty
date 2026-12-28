/// The Arabic strings of attachments. `strings_en.dart` holds the same keys; a test checks it.
const Map<String, String> attachmentsAr = {
  // The files of a record
  'attachments.title': 'المرفقات',
  'attachments.empty': 'لا توجد ملفات بعد.',
  'attachments.images_only': 'يعرض التطبيق الصور فقط حاليًا. افتح الملفات الأخرى من الموقع.',
  'attachments.no_app': 'لا يوجد على هاتفك تطبيق يفتح هذا الملف.',
  'attachments.ends_on': 'ينتهي يوم {date}',
  'attachments.ended_on': 'انتهى يوم {date}',
  'attachments.size_kb': '{count} ك.ب',
  'attachments.size_mb': '{count} م.ب',
  'attachments.look.pdf': 'PDF',
  'attachments.look.word': 'Word',
  'attachments.look.excel': 'Excel',
  'attachments.look.csv': 'CSV',
  'attachments.look.text': 'نص',
  'attachments.look.other': 'ملف',

  // Adding
  'attachments.add': 'أضف ملفات',
  'attachments.kind': 'نوع الملف',
  'attachments.kind.receipt': 'إيصال',
  'attachments.kind.invoice': 'فاتورة',
  'attachments.kind.contract': 'عقد',
  'attachments.kind.warranty': 'ضمان',
  'attachments.kind.statement': 'كشف حساب',
  'attachments.kind.other': 'شيء آخر',
  'attachments.ends': 'تاريخ الانتهاء',
  'attachments.ends_none': 'غير محدد',
  'attachments.ends_clear': 'امسح تاريخ الانتهاء',
  'attachments.ends_help': 'اختياري. إذا حددته، يذكّرك التطبيق قبله بأسبوعين، أو في اليوم التالي إذا كان أقرب من ذلك.',
  'attachments.from.camera': 'صوّر',
  'attachments.from.gallery': 'الصور',
  'attachments.from.files': 'الملفات',
  'attachments.accepted': 'صور أو PDF أو Word أو Excel أو CSV أو نص، حتى {max} م.ب للملف.',
  'attachments.preparing': 'نجهّز ملفاتك. قد يستغرق ذلك لحظات.',
  'attachments.after_saving': 'تُضاف الملفات بعد الحفظ.',
  'attachments.adding': 'إضافة الملفات',
  'attachments.saved_adding': 'تم الحفظ. بقيت إضافة ملفاتك.',
  'attachments.left_workspace':
      'انتقلت إلى مساحة عمل أخرى، ولم تُضف الملفات التي لم تصل. لإضافتها ارجع إلى مساحة العمل السابقة.',
  'attachments.go_on': 'متابعة',

  // On its way
  'attachments.waiting': 'في الانتظار',
  'attachments.sending': 'جارٍ الرفع',
  'attachments.checking': 'انقطع الاتصال. نتأكد إن كان الملف قد وصل.',
  'attachments.unsure': 'انقطع الاتصال، وربما وصل الملف. حدّثنا القائمة: إن وجدته فيها فلا ترفعه مرة أخرى.',
  'attachments.unchecked': 'انقطع الاتصال، وربما وصل الملف. تعذّر تحديث القائمة لنتأكد.',
  'attachments.load_list': 'حدّث القائمة',
  'attachments.send_again': 'ارفعه مرة أخرى',
  'attachments.remove': 'أزله من هنا',
  'attachments.leave_title': 'ما زالت ملفاتك تُرفع',
  'attachments.leave_confirm': 'إذا خرجت الآن فقد لا تُضاف الملفات التي لم يكتمل رفعها.',
  'attachments.leave': 'اخرج',
  'attachments.stay': 'انتظر',

  // Deleting
  'attachments.delete': 'احذف الملف',
  'attachments.delete_named': 'احذف {name}',
  'attachments.delete_title': 'حذف {name}؟',
  'attachments.delete_confirm': 'يُحذف الملف نهائيًا لكل من يراه.',
  'attachments.deleted': 'حُذف الملف.',

  // What went wrong
  'attachments.error.empty': 'هذا الملف فارغ.',
  'attachments.error.too_large': 'هذا الملف كبير. أكبر حجم هو {max} م.ب.',
  'attachments.error.type': 'لا يمكن إضافة هذا النوع. استخدم صورة أو PDF أو Word أو Excel أو CSV أو نصًا.',
  'attachments.error.storage_full': 'امتلأت مساحة التخزين في باقتك. احذف ملفات لا تحتاجها ثم حاول مرة أخرى.',
  'attachments.error.too_many': 'رفعت ملفات كثيرة في وقت قصير. انتظر دقيقة ثم حاول مرة أخرى.',
  'attachments.error.too_many_seconds':
      'رفعت ملفات كثيرة في وقت قصير. انتظر ثم حاول مرة أخرى. الثواني المتبقية: {seconds}.',
  'attachments.error.not_stored': 'لم نتمكن من حفظ الملف، ولم يُضف شيء. حاول مرة أخرى.',
  'attachments.error.not_allowed': 'لا يسمح هاتفك للتطبيق باستخدام الكاميرا أو الصور. اسمح له من إعدادات الهاتف.',
  'attachments.error.no_pick': 'تعذّر اختيار الملف. حاول مرة أخرى.',
  'attachments.error.unreadable': 'لا يستطيع هاتفك عرض هذه الصورة. افتحها من الموقع.',

  // The activity log
  'activity.action.attachment.added': 'أضاف ملفًا',
  'activity.action.attachment.deleted': 'حذف ملفًا',
  'activity.action.attachment.expiry_reminded': 'تذكير باقتراب انتهاء ملف',
};
