import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money.dart';
import '../../../core/money/money_formatter.dart';
import '../../projects/projects_feature.dart' show counted, isolate;
import '../../transactions/transactions_feature.dart' show todayOnPhone;
import '../domain/days.dart';
import '../domain/forecast.dart';
import '../domain/scenario.dart';

/// What a salary is called. The API has the name of the next income, and not of what kind it is.
final _salary = RegExp('salary|payday|wage|راتب|مرتب', caseSensitive: false);

bool isPayday(String? title) => title != null && _salary.hasMatch(title);

/// The sentences that the home page, the page Ahead, what is tried and the calendar have together. [today] is the day of the
/// workspace in the answer they are about. For an answer that is shown once more because the API is out of reach,
/// [isOld], nobody knows how far away a day is: then no day is called today, or near.
class AheadWords {
  const AheadWords(this.strings, this.format, {required this.today, this.isOld = false});

  /// Watches what the amounts look like.
  factory AheadWords.of(AppStrings strings, WidgetRef ref, {required String today, bool isOld = false}) =>
      AheadWords(strings, ref.watch(moneyFormatterProvider), today: today, isOld: isOld);

  final AppStrings strings;
  final MoneyFormatter format;
  final String today;
  final bool isOld;

  static const _daysWithoutYear = 300;

  String _long(int month) => strings.t('month.$month');
  String _short(int month) => strings.t('date.month.$month');

  String _day(String day, String Function(int month) nameOf) {
    final date = DateTime.parse(day);
    final isFar = daysBetween(today, day).abs() > _daysWithoutYear;
    final values = {'day': date.day, 'month': nameOf(date.month), 'year': date.year};
    return strings.t(isFar ? 'forecast.day_year' : 'forecast.day', values);
  }

  /// `15 Jan`, with its year when it is far away. Arabic has only the long name.
  String day(String day) => _day(day, _short);

  /// `15 January`, for a sentence.
  String longDay(String day) => _day(day, _long);

  /// `Thursday, 14 January`
  String weekday(String day) {
    final date = DateTime.parse(day);
    return strings.t('forecast.weekday', {
      'weekday': strings.t('time.weekday.${date.weekday}'),
      'day': date.day,
      'month': strings.t('month.${date.month}'),
    });
  }

  /// `15 Jan · in 3 days`
  String dayAndWhen(String on) {
    final away = daysBetween(today, on);
    final when = isOld
        ? null
        : away == 0
        ? strings.t('forecast.when.today')
        : away == 1
        ? strings.t('forecast.when.tomorrow')
        : away > 1
        ? counted(strings, 'forecast.when.in', away)
        : null;
    return when == null ? day(on) : '${day(on)} · $when';
  }

  /// "until payday on 28 January", "until the end of the month".
  String untilText(Until until) {
    if (!until.isIncome) return strings.t('forecast.until.month_end');
    final values = {'day': longDay(until.on)};
    if (isPayday(until.title)) return strings.t('forecast.until.payday', values);
    if (until.title case final title?) {
      return strings.t('forecast.until.named', {...values, 'title': isolate(title)});
    }
    return strings.t('forecast.until.income', values);
  }

  /// "on 26 March, 2 days before your salary"
  String lowestText(Lowest lowest) {
    if (lowest.on == today && !isOld) return strings.t('forecast.lowest.today');
    final next = lowest.nextIncome;
    final values = {'day': longDay(lowest.on)};
    if (next == null) return strings.t('forecast.lowest.on', values);
    final income = isPayday(next.title)
        ? strings.t('forecast.your_salary')
        : next.title == null
        ? strings.t('forecast.next_income')
        : isolate(next.title!);
    return counted(strings, 'forecast.lowest.before', daysBetween(lowest.on, next.on), {...values, 'income': income});
  }

  String missingText(List<String> currencies) => strings.t('forecast.missing', {
    'currencies': currencies.map(format.currencyLabel).join(strings.t('common.list_separator')),
  });

  /// What a movement is called: its title, who it is from, or the general name of what it is.
  String nameOf(Movement movement) {
    final Movement(:title, :contact, :kind, :isIn) = movement;
    if (title != null && title.isNotEmpty) return title;
    // Who it is from says more than "invoice".
    if (contact != null && movement.recordType == 'due') return contact;
    return strings.maybe('forecast.kinds.$kind') ?? contact ?? strings.t('forecast.kinds.${isIn ? 'in' : 'out'}');
  }

  /// `February`, with its year when that is another one. [month] is `YYYY-MM`.
  String month(String month) => _month(month, _long);

  /// `Feb`, where there is little room.
  String shortMonth(String month) => _month(month, _short);

  String _month(String month, String Function(int month) nameOf) {
    final name = nameOf(int.parse(month.substring(5, 7)));
    return month.startsWith(today.substring(0, 4)) ? name : '$name ${month.substring(0, 4)}';
  }

  // What is tried ---------------------------------------------------------------------------------------------------------

  /// What it would do to the lowest balance, without a minus that stands alone.
  String outcomeText(Outcome outcome) {
    final Money(:amount, :currency) = outcome.lowest.balance;
    if (amount < 0) {
      return strings.t('planning.outcome.short', {
        'amount': format.format(Money(-amount, currency)),
        'day': longDay(outcome.lowest.on),
      });
    }
    final key = outcome.lowestChange < 0
        ? 'planning.outcome.falls'
        : outcome.lowestChange > 0
        ? 'planning.outcome.better'
        : outcome.endChange == 0
        ? 'planning.outcome.nothing'
        : 'planning.outcome.same';
    return strings.t(key, {'amount': format.format(outcome.lowest.balance)});
  }

  /// What it comes to when it has [size] changes, and why some of them do nothing.
  List<String> outcomeLines(Outcome outcome, {required int size}) => [
    if (outcome.ignored.length < size) outcomeText(outcome),
    ...{for (final reason in outcome.ignored) ?strings.maybe('planning.ignored.$reason')},
  ];

  String adjustmentText(Adjustment adjustment, Map<String, String> items) {
    String named(String? title) => title == null || title.isEmpty ? strings.t('planning.something') : isolate(title);
    String item(String id) => switch (items[id]) {
      final title? when title.isNotEmpty => isolate(title),
      _ => strings.t('planning.missing_item'),
    };
    return switch (adjustment) {
      Purchase(:final title, :final on, :final amount) => strings.t('planning.changes.purchase', {
        'title': named(title),
        'amount': format.format(amount),
        'day': day(on),
      }),
      Monthly(:final title, :final on, :final amount, :final isIn) => strings.t(
        isIn ? 'planning.changes.monthly.in' : 'planning.changes.monthly.out',
        {'title': named(title), 'amount': format.format(amount), 'day': day(on)},
      ),
      ChangeItem(:final itemId, :final from, :final amount) => strings.t('planning.changes.change_item', {
        'title': item(itemId),
        'amount': format.format(amount),
        'month': month(from),
      }),
      LeaveOut(:final itemId) => strings.t('planning.changes.leave_out', {'title': item(itemId)}),
    };
  }
}

/// Today for a form that stands on an answer with the day [today]: an old answer can be from a day that has passed.
String todayFor(WidgetRef ref, String today, {required bool isOld}) {
  final phone = isOld ? todayOnPhone(ref) : today;
  return phone.compareTo(today) > 0 ? phone : today;
}
