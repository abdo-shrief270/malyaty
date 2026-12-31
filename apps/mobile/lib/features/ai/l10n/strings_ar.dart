/// The Arabic strings of what everything built on Claude shares. `strings_en.dart` holds the same keys; a test checks it.
const Map<String, String> aiAr = {
  'claude.send': 'إرسال',
  'claude.photo': 'أضف صورة',

  // The agreement. Change it together with `claudeTextVersion`.
  'claude.consent.title': 'Claude يقرأ ما ترسله إليه',
  'claude.consent.sent':
      'رسائلك وصورك، وما يلزم من بياناتك المالية للرد، تُرسل إلى Anthropic، الشركة التي تطوّر Claude.',
  'claude.consent.asks': 'لا يحفظ Claude شيئًا ولا يغيّره ولا يحذفه بدونك. أنت توافق على كل خطوة.',
  'claude.consent.undo': 'يمكنك إيقافه وحذف محادثاتك من «المزيد» ثم «Claude».',
  'claude.consent.old_app': 'تغيّر هذا النص بعد إصدار تطبيقك. حدّث التطبيق، أو وافق من الموقع.',

  // The page under "More"
  'claude.settings.title': 'Claude',
  'claude.settings.text': 'يقرأ Claude ما ترسله إليه، ويجيب عن أسئلتك عن أموالك، ويجهّز لك ما تريد تسجيله لتوافق عليه.',
  'claude.settings.agreed': 'وافقت في {date} على إرسال رسائلك وصورك، وما يلزم من بياناتك المالية للرد، إلى Anthropic.',
  'claude.settings.agreed_once': 'وافقت على إرسال رسائلك وصورك، وما يلزم من بياناتك المالية للرد، إلى Anthropic.',
  'claude.settings.not_agreed': 'لم توافق بعد، فلا يُرسل شيء إلى Claude.',
  'claude.settings.agree': 'موافق',
  'claude.settings.back': 'ليس الآن',
  'claude.settings.unavailable': 'لا يمكن استخدام Claude هنا بعد.',
  'claude.settings.stop': 'إيقافه وحذف محادثاتي',
  'claude.settings.stop_title': 'هل توقف استخدام Claude؟',
  'claude.settings.stop_text':
      'تُحذف كل محادثاتك نهائيًا، في كل مساحات العمل. ما حفظته منها يبقى. ويمكنك البدء من جديد في أي وقت.',
  'claude.settings.stopped': 'حُذفت محادثاتك. لن يُرسل شيء إلى Claude بعد الآن.',
};
