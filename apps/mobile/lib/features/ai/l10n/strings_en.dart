/// The English strings of what everything built on Claude shares. `strings_ar.dart` holds the same keys; a test checks it.
const Map<String, String> aiEn = {
  'claude.send': 'Send',
  'claude.photo': 'Add a photo',

  // Speaking
  'claude.voice': 'Speak instead of typing',
  'claude.voice.stop': 'Stop listening',
  'claude.voice.listening': 'Listening. Say it in your own words.',
  'claude.voice.first_title': 'Speak instead of typing',
  'claude.voice.first': 'The company behind the speech recognition of your phone may process the sound. We get only the words, once you send them.',
  'claude.voice.first_go': 'Continue',
  'claude.voice.nothing': 'Nothing was heard. Try again, a little closer to the phone.',
  'claude.voice.refused': 'The app may not use the microphone. You can allow it in the settings of your phone.',
  'claude.voice.unavailable': 'This phone cannot turn speech into words in this language.',
  'claude.voice.failed': 'Listening broke off. Try again, or type it.',

  // The agreement. Change it together with `claudeTextVersion`.
  'claude.consent.title': 'Claude reads what you send it',
  'claude.consent.sent': 'Your messages and photos go to Anthropic, the company that makes Claude, with the data needed to answer: accounts, amounts, budgets, goals, what is owed and what repeats, loans between people and shared costs, credit cards and instalments, what you own, your car and its costs, descriptions, notes, contacts, projects, time and invoices. What your zakat comes to goes only when you ask about it.',
  'claude.consent.asks': 'Claude cannot save, change or delete anything without you. You approve each step.',
  'claude.consent.undo': 'You can stop this and delete your chats under "More", then "Claude".',
  'claude.consent.again': 'Claude can help with more now, so what it gets has changed since you agreed. Nothing is sent until you agree again. Your chats are still here.',
  'claude.consent.old_app': 'This text has changed since your app was made. Update the app, or agree on the website.',

  // The page under "More"
  'claude.settings.title': 'Claude',
  'claude.settings.text':
      'Claude reads what you send it, answers questions about your money and prepares entries for you to approve.',
  'claude.settings.agreed':
      'You agreed on {date} that your messages and photos, and the data needed to answer, go to Anthropic.',
  'claude.settings.agreed_once':
      'You agreed that your messages and photos, and the data needed to answer, go to Anthropic.',
  'claude.settings.not_agreed': 'You have not agreed, so nothing is sent to Claude.',
  'claude.settings.agree': 'Agree',
  'claude.settings.back': 'Not now',
  'claude.settings.unavailable': 'Claude cannot be used here yet.',
  'claude.settings.stop': 'Stop and delete my chats',
  'claude.settings.stop_title': 'Stop using Claude?',
  'claude.settings.stop_text': 'All your chats, and what Claude wrote about your months, are deleted for good, in every workspace. What you saved from them stays. You can start again any time.',
  'claude.settings.stopped': 'Your chats are deleted. Nothing is sent to Claude any more.',
};
