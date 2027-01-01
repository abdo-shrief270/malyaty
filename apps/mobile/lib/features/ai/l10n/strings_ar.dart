/// The Arabic strings of what everything built on Claude shares. `strings_en.dart` holds the same keys; a test checks it.
const Map<String, String> aiAr = {
  'claude.send': 'إرسال',
  'claude.photo': 'أضف صورة',

  // Speaking
  'claude.voice': 'تحدّث بدل الكتابة',
  'claude.voice.stop': 'إيقاف الاستماع',
  'claude.voice.listening': 'نستمع إليك. قلها بكلماتك.',
  'claude.voice.first_title': 'تحدّث بدل الكتابة',
  'claude.voice.first':
      'قد تعالج الصوتَ الشركةُ التي توفّر لهاتفك تحويل الكلام إلى كلمات. ولا يصلنا إلا الكلمات عندما ترسلها.',
  'claude.voice.first_go': 'متابعة',
  'claude.voice.nothing': 'لم نسمع شيئًا. حاول مجددًا وأنت أقرب إلى الهاتف.',
  'claude.voice.refused': 'لا يُسمح للتطبيق باستخدام الميكروفون. يمكنك السماح به من إعدادات هاتفك.',
  'claude.voice.unavailable': 'لا يستطيع هذا الهاتف تحويل الكلام إلى كلمات بهذه اللغة.',
  'claude.voice.failed': 'انقطع الاستماع. حاول مجددًا أو اكتبها.',

  // The agreement. Change it together with `claudeTextVersion`.
  'claude.consent.title': 'Claude يقرأ ما ترسله إليه',
  'claude.consent.sent': 'رسائلك وصورك تُرسل إلى Anthropic، الشركة التي تطوّر Claude، ومعها ما يلزم من بياناتك للرد: الحسابات والمبالغ، والميزانيات والأهداف، وما لك وما عليك وما يتكرر، والسلف بين الناس والمصروفات المقسومة، وبطاقات الائتمان والأقساط، وما تملكه، وسيارتك ومصاريفها، والأوصاف والملاحظات، وجهات الاتصال والمشاريع والوقت والفواتير. أما حساب زكاتك فلا يُرسل إلا إذا سألت عنه.',
  'claude.consent.asks': 'لا يحفظ Claude شيئًا ولا يغيّره ولا يحذفه بدونك. أنت توافق على كل خطوة.',
  'claude.consent.undo': 'يمكنك إيقافه وحذف محادثاتك من «المزيد» ثم «Claude».',
  'claude.consent.again': 'صار Claude يساعدك في أشياء أكثر، فتغيّر ما يُرسل إليه منذ وافقت. لن يُرسل شيء حتى توافق من جديد. محادثاتك ما زالت موجودة.',
  'claude.consent.old_app': 'تغيّر هذا النص بعد إصدار تطبيقك. حدّث التطبيق، أو وافق من الموقع.',

  // The page under "More"
  'claude.settings.title': 'Claude',
  'claude.settings.text': 'يقرأ Claude ما ترسله إليه، ويجيب عن أسئلتك عن أموالك، ويجهّز لك ما تريد تسجيله لتوافق عليه.',
  'claude.settings.agreed': 'وافقت في {date} على إرسال رسائلك وصورك، وما يلزم من بياناتك للرد، إلى Anthropic.',
  'claude.settings.agreed_once': 'وافقت على إرسال رسائلك وصورك، وما يلزم من بياناتك للرد، إلى Anthropic.',
  'claude.settings.not_agreed': 'لم توافق بعد، فلا يُرسل شيء إلى Claude.',
  'claude.settings.agree': 'موافق',
  'claude.settings.back': 'ليس الآن',
  'claude.settings.unavailable': 'لا يمكن استخدام Claude هنا بعد.',
  'claude.settings.stop': 'إيقافه وحذف محادثاتي',
  'claude.settings.stop_title': 'هل توقف استخدام Claude؟',
  'claude.settings.stop_text': 'تُحذف كل محادثاتك وما كتبه Claude عن شهورك نهائيًا، في كل مساحات العمل. ما حفظته منها يبقى. ويمكنك البدء من جديد في أي وقت.',
  'claude.settings.stopped': 'حُذفت محادثاتك. لن يُرسل شيء إلى Claude بعد الآن.',
};
