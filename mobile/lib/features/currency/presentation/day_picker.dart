import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';

/// `2026-12-22`, as the API takes a day.
String isoDay(DateTime day) =>
    '${day.year.toString().padLeft(4, '0')}-${day.month.toString().padLeft(2, '0')}-'
    '${day.day.toString().padLeft(2, '0')}';

/// Picks a day (`YYYY-MM-DD`) from the calendar, with Western digits in both languages as everywhere in the app:
/// Flutter's own calendar mixes two kinds in Arabic. [today] is today in the workspace. Returns null when it was closed
/// without a choice.
Future<String?> pickDay(
  BuildContext context, {
  required String current,
  required String first,
  required String last,
  required String today,
}) async {
  final (from, to) = (DateTime.parse(first), DateTime.parse(last));
  final shown = DateTime.tryParse(current) ?? to;
  final picked = await showDatePicker(
    context: context,
    initialDate: shown.isAfter(to)
        ? to
        : shown.isBefore(from)
        ? from
        : shown,
    firstDate: from,
    lastDate: to,
    currentDate: DateTime.tryParse(today),
    // Typing a date is left out: its field reads another order of day and month in each language.
    initialEntryMode: DatePickerEntryMode.calendarOnly,
    calendarDelegate: _AppCalendar(context.strings),
    builder: (context, child) => DatePickerTheme(
      // The date and the month fit their lines on a small phone with large text too.
      data: const DatePickerThemeData(
        headerHeadlineStyle: AppText.workspaceName,
        toggleButtonTextStyle: AppText.caption,
      ),
      child: child!,
    ),
  );
  return picked == null ? null : isoDay(picked);
}

/// Dates in the calendar as the app writes them.
class _AppCalendar extends GregorianCalendarDelegate {
  const _AppCalendar(this.strings);

  final AppStrings strings;

  @override
  String formatMonthYear(DateTime date, MaterialLocalizations localizations) =>
      '${strings.t('date.month.${date.month}')} ${date.year}';

  @override
  String formatYear(int year, MaterialLocalizations localizations) => '$year';

  @override
  String formatMediumDate(DateTime date, MaterialLocalizations localizations) => formatDay(strings, date);

  @override
  String formatFullDate(DateTime date, MaterialLocalizations localizations) => formatDay(strings, date);
}
