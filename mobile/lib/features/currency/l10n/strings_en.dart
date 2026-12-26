/// English. `strings_ar.dart` holds the same keys; a test checks it.
const Map<String, String> currencyEn = {
  // The rates of a day
  'rates.title': 'Exchange rates',
  'rates.today': 'Today, {date}',
  'rates.day_help': 'Tap to choose another day.',
  'rates.show_today': 'Show today',
  'rates.search': 'Search for a currency',
  'rates.others': 'Other currencies',
  'rates.empty': 'No rates are known for this day.',
  'rates.read_only': 'Your role lets you see the rates but not set your own.',
  'rates.line': '{one} = {price}',
  'rates.line_about': '{one} ≈ {price}',

  // Where a rate comes from
  'rates.from_feed': 'Daily rate · {date}',
  'rates.older': 'Latest rate before this day: {date}',
  'rates.yours': 'Your rate for this day',
  'rates.published_by': 'Published by {provider}',
  'rates.none': 'No rate is known for this currency on this day.',

  // The workspace's own rate
  'rates.set': 'Set your own rate',
  'rates.change_yours': 'Change your rate',
  'rates.question': 'How much is {one}, in {currency}?',
  'rates.turn': 'Enter the price of {one} instead',
  'rates.preview': 'This means',
  'rates.far': 'This is far from the rate above. Check the number and which currency comes first.',
  'rates.day_only': 'It counts for {date} only. Transactions already saved keep their rate.',
  'rates.saved': 'Your rate for {date} is saved.',
  'rates.remove': 'Remove your rate',
  'rates.remove_title': 'Remove your rate?',
  'rates.remove_confirm': 'The daily rate counts again for {date}. Transactions already saved keep their rate.',
  'rates.removed': 'Your rate is removed.',
  'rates.removed_already': 'Your rate for this day was already removed.',
  'rates.error_zero': 'The rate must be more than zero.',
  'rates.error_decimals': 'Use 8 digits after the point at most.',
  'rates.error_large': 'This rate is too large.',

  // The module is off
  'rates.off': 'Exchange rates are off in this workspace. They belong to the feature “{module}”.',
  'rates.off_ask': 'Ask the owner of the workspace, or whoever manages its features, to turn it on.',
  'rates.off_manage': 'You can turn it on in “Features”.',

  // The parts for forms
  'rates.pick_currency': 'Choose a currency',
  'amount.reads_as': 'This is {number}',
  'amount.read_other': 'I mean {number}',
  'amount.number': 'Write a number, such as 1250.50.',
  'amount.decimals': 'Digits after the point for {currency}: {count} at most.',
  'amount.no_decimals': 'Amounts in {currency} have nothing after the point. Enter a whole number.',
  'amount.too_large': 'This amount is too large.',
  'amount.change_currency': 'Choose another currency',

  // What the activity log says was done
  'activity.action.exchange_rate.overridden': 'Set an exchange rate',
  'activity.action.exchange_rate.override_removed': 'Removed an exchange rate',
};
