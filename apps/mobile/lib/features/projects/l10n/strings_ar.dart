/// Projects and what stands on them, and the words about work that time and invoices use too.
const projectsAr = <String, String>{
  'nav.projects': 'المشاريع',

  'work.hours': '{count} س',
  'work.minutes': '{count} د',
  'work.draft_invoice': 'فاتورة مسودة',

  'projects.one': 'المشروع',
  'projects.picker.title': 'اختر مشروعًا',
  'projects.picker.empty': 'لا يوجد مشروع لتختاره بعد.',

  'projects.unsure.new': 'لم يصلنا رد، فربما أُضيف المشروع. راجع القائمة قبل أن تحاول مرة أخرى.',
  'projects.unsure.change': 'لم يصلنا رد، فربما لم تُحفظ تعديلاتك. احفظ مرة أخرى لتتأكد.',
  'projects.unsure.act': 'لم يصلنا رد، فربما تم ذلك. راجعه قبل أن تحاول مرة أخرى.',
  'projects.stage.unsure_new': 'لم يصلنا رد، فربما أُضيفت المرحلة. راجع المراحل قبل أن تحاول مرة أخرى.',

  'projects.error.in_use': 'توجد معاملات أو مبالغ مستحقة أو فواتير أو ساعات عمل على هذا المشروع، فلا يمكن حذفه. اجعله منتهيًا أو ملغى بدلًا من ذلك، وتبقى سجلاته.',
  'projects.error.is_billed': 'طُلب من العميل دفع جزء من هذا المشروع، فلا يمكن تغيير العميل أو العملة.',
  'projects.error.stage_on_invoice':
      'هذه المرحلة في مسودة فاتورة، فيبقى مبلغها كما هو. أزلها من المسودة أولًا، ثم غيّره.',
  'projects.error.stage_is_fixed': 'طُلب من العميل دفع هذه المرحلة أو أنها في فاتورة، فتبقى كما هي.',
  'projects.error.stage_not_planned': 'هذه المرحلة مستحقة على العميل بالفعل أو موجودة في فاتورة.',
  'projects.error.stage_not_due': 'هذه المرحلة ليست مستحقة على العميل وحدها.',
  'projects.error.stage_has_payments': 'دفع العميل جزءًا من هذه المرحلة. أزل دفعاتها أولًا، ثم تراجع عنها.',
  'projects.error.in_progress': 'ما زال طلبك الأول قيد الحفظ. انتظر لحظة ثم راجع مرة أخرى.',

  'activity.action.project.created': 'أضاف مشروعًا',
  'activity.action.project.updated': 'عدّل مشروعًا',
  'activity.action.project.deleted': 'حذف مشروعًا',
  'activity.action.milestone.created': 'أضاف مرحلة إلى مشروع',
  'activity.action.milestone.updated': 'عدّل مرحلة في مشروع',
  'activity.action.milestone.deleted': 'حذف مرحلة من مشروع',
};
