/// The English strings of the notifications, in the words of the web (`apps/web/layers/notifications/i18n`).
const Map<String, String> notificationsEn = {
  // The bell and the list
  'notifications.title': 'Notifications',
  'notifications.channel': 'Reminders',
  'notifications.read_all': 'Mark all as read',
  'notifications.read_all_failed': 'We got no answer, so some may still be marked as not read.',
  'notifications.today': 'Today',
  'notifications.earlier': 'Earlier',
  'notifications.yesterday': 'Yesterday',
  'notifications.day': '{month} {day}',
  'notifications.unread': 'Not read:',
  'notifications.empty': 'Nothing yet. What is due, late or recorded by itself shows up here.',
  'notifications.not_read': 'We got no answer, so it may still be marked as not read.',

  // Reminders on this phone
  'notifications.push.offer': 'Get reminders on this device',
  'notifications.push.no_amounts': 'Amounts are never shown on a locked screen',
  'notifications.push.turn_on': 'Turn on',
  'notifications.push.on': 'Reminders come to this device now.',
  'notifications.push.failed': 'It could not be turned on. Check your connection and try again.',
  'notifications.push.unavailable': 'Reminders on devices are not available right now.',
  'notifications.push.refused':
      "Your phone does not let this app show notifications. Allow them in the phone's settings, then come back.",
  'notifications.push.phone_settings': "Open the phone's settings",
  'notifications.push.no_phone_settings':
      "The phone's settings did not open. Open them yourself and look for the notifications of this app.",

  // A tap on a push from another workspace
  'notifications.other_workspace.title': 'Go to {name}?',
  'notifications.other_workspace.help':
      'This notification is from there. What is open here closes, and what you have not saved is lost.',
  'notifications.other_workspace.go': 'Go there',
  'notifications.not_member': 'This notification is from a workspace you are not in any more.',

  // What the member gets
  'notifications.preferences.action': 'Choose what you get',
  'notifications.preferences.what': 'What to tell you',
  'notifications.preferences.in_app': 'Everything is also in the app.',
  'notifications.preferences.for_workspace': 'These choices are for {name}.',
  'notifications.preferences.push': 'Device',
  'notifications.preferences.email': 'Email',
  'notifications.preferences.on_device': '{name}: on your devices',
  'notifications.preferences.by_email': '{name}: by email',
  'notifications.preferences.unverified': 'No email goes out until you confirm your address.',
  'notifications.preferences.verify': 'Confirm your address',
  'notifications.preferences.unsure': 'We got no answer, so the change may not be saved. Check what is chosen.',
  'notifications.preferences.not_saved': 'This was not saved. {reason}',
  'notifications.preferences.when': 'When',
  'notifications.preferences.remind_me': 'Remind me',
  'notifications.preferences.days.1': '1 day before',
  'notifications.preferences.days.2': '2 days before',
  'notifications.preferences.days.3': '3 days before',
  'notifications.preferences.days.7': '7 days before',
  'notifications.preferences.hours': 'Between {from} and {to}',
  'notifications.preferences.clock.morning': '{time} in the morning',
  'notifications.preferences.clock.afternoon': '{time} in the afternoon',
  'notifications.preferences.clock.evening': '{time} in the evening',
  'notifications.preferences.digests.title': 'Summary by email',
  'notifications.preferences.digests.weekly': 'Every week',
  'notifications.preferences.digests.monthly': 'Every month',
  'notifications.preferences.digests.text': 'What came in, what went out, what is coming',

  // Devices
  'notifications.devices.title': 'Your devices',
  'notifications.devices.this_phone': 'This phone',
  'notifications.devices.send': 'Send a try',
  'notifications.devices.sent': 'On its way. It can take a moment.',
  'notifications.devices.too_many': 'That is enough tries for now. Try again in an hour.',
  'notifications.devices.remove': 'Remove',
  'notifications.devices.removed': 'No more reminders on that device.',
  'notifications.devices.of': '{action}: {name}',
  'notifications.devices.none': 'No device gets reminders yet.',
  'notifications.devices.app': 'Phone app',
  'notifications.devices.browser': 'Browser',
  'notifications.devices.sent_here':
      'On its way. Leave the app to see it: while the app is open, the phone shows nothing.',
  'notifications.devices.sent_unsure': 'We got no answer, so it may not be sent.',
  'notifications.devices.gone': 'This device does not get reminders any more.',
  'notifications.devices.remove_title': 'Stop reminders on {name}?',
  'notifications.devices.remove_help': 'You can turn them on again on that device at any time.',
  'notifications.devices.remove_unsure': 'We got no answer, so it may still get reminders.',
};
