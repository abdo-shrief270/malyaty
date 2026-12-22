import '../../app/app_strings.dart';

/// A day for people: `25 ديسمبر 2026` in Arabic, `Dec 25, 2026` in English. Western digits and the Gregorian
/// calendar in both languages (design system §5, docs/01-architecture.md §18).
String formatDay(AppStrings strings, DateTime date) => strings.t('date.day', {
  'day': date.day,
  'month': strings.t('date.month.${date.month}'),
  'year': date.year,
});

/// A business date from the API (`YYYY-MM-DD`), shown as it is when it cannot be read.
String formatIsoDay(AppStrings strings, String isoDate) {
  final date = DateTime.tryParse(isoDate);
  return date == null ? isoDate : formatDay(strings, date);
}

/// A moment from the API (UTC), in the phone's time: the day and `14:05`.
String formatMoment(AppStrings strings, DateTime moment) {
  final local = moment.toLocal();
  final time = '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';
  return strings.t('date.moment', {'day': formatDay(strings, local), 'time': time});
}
