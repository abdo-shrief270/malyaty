import '../../../app/app_strings.dart';
import '../domain/project.dart';
import '../domain/work.dart';

// Hours, counts and invoice numbers in words, the same on every screen about work.

/// [text] on its own inside a sentence of the other direction: a name, or the number of an invoice.
String isolate(String text) => '\u2068$text\u2069';

/// `1,250` with a comma every three.
String _count(int value) => value.toString().replaceAllMapped(RegExp(r'(?<=\d)(?=(\d{3})+$)'), (_) => ',');

/// The form of [key] for [count] (`$key.few`), or the general one.
String counted(AppStrings strings, String key, int count, [Map<String, Object?> values = const {}]) {
  final form = '$key.${countForm(strings.languageCode, count)}';
  return strings.t(strings.maybe(form) == null ? '$key.other' : form, {...values, 'count': _count(count)});
}

/// `3 h 30 min`, `3 h`, `45 min`.
String duration(AppStrings strings, int minutes) {
  final (hours, rest) = (minutes ~/ 60, minutes % 60);
  return [
    if (hours > 0 || rest == 0) strings.t('work.hours', {'count': _count(hours)}),
    if (rest > 0) strings.t('work.minutes', {'count': rest}),
  ].join(' ');
}

/// Whole hours, where the minutes say nothing: `38 h`.
String roughly(AppStrings strings, int minutes) =>
    minutes < 600 ? duration(strings, minutes) : strings.t('work.hours', {'count': _count((minutes + 30) ~/ 60)});

/// Its number, or that it is a draft without one.
String invoiceName(AppStrings strings, WorkInvoice invoice) =>
    invoice.number == null ? strings.t('work.draft_invoice') : isolate(invoice.number!);
