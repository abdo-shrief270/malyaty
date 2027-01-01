import 'package:flutter/widgets.dart' show Locale;
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/core/money/money_formatter.dart';
import 'package:malyaty/features/forecast/domain/chart.dart';
import 'package:malyaty/features/forecast/domain/days.dart';
import 'package:malyaty/features/forecast/domain/forecast.dart';
import 'package:malyaty/features/forecast/domain/scenario.dart';
import 'package:malyaty/features/forecast/presentation/words.dart';

AheadWords words(String language, {String today = '2026-12-22', bool isOld = false}) => AheadWords(
  AppStrings(Locale(language), FeatureIndex(featureRegistry).strings),
  MoneyFormatter(languageCode: language, hidden: false, exponents: const {'KWD': 3}),
  today: today,
  isOld: isOld,
);

Money egp(int amount) => Money(amount, 'EGP');

/// Without the marks that keep a name in its own direction.
String plain(String text) => text.replaceAll(RegExp('[\u2066-\u2069]'), '');

void main() {
  group('days', () {
    test('are counted without the zone or the clock of the phone', () {
      expect(addDays('2026-12-31', 1), '2027-01-01');
      // The day the clock changes in Egypt, in both directions.
      expect(addDays('2027-04-29', 2), '2027-05-01');
      expect(daysBetween('2027-04-29', '2027-05-01'), 2);
      expect(daysBetween('2027-10-30', '2027-10-28'), -2);
      expect(addMonths('2026-12', 2), '2027-02');
      expect(addMonths('2027-01', -1), '2026-12');
    });

    test('the forecast is asked for as many months as reach the day', () {
      expect(monthsTo('2026-12-22', '2027-01-05'), 1);
      expect(monthsTo('2026-12-22', '2027-01-22'), 1);
      expect(monthsTo('2026-12-22', '2027-01-23'), 2);
      expect(monthsTo('2027-01-31', '2027-02-28'), 1);
      expect(monthsTo('2026-12-22', '2029-01-01'), 12);
    });
  });

  group('the grid of a chart', () {
    test('has round numbers with zero and room above', () {
      final grid = ChartGrid([4625000, 2700000], unit: 100);
      expect([for (final tick in grid.ticks) grid.words(tick)], ['0', '20k', '40k', '60k']);
      expect(grid.at(grid.ticks.last), 0);
      expect(grid.at(0), 1);
    });

    test('goes under zero, and counts in what fits', () {
      final below = ChartGrid([-1200000, 600000], unit: 100);
      expect(below.ticks.first, lessThanOrEqualTo(-1200000));
      expect(below.ticks, contains(0));
      expect(below.words(below.ticks.first), startsWith('-'));
      expect(ChartGrid([40000], unit: 100).counts, ChartUnit.one);
      expect(ChartGrid([600000000], unit: 100).counts, ChartUnit.m);
      // Three decimals: the same words for the same money.
      expect(ChartGrid([46250000], unit: 1000).words(20000000), '20k');
    });

    test('nothing at all has lines too', () {
      final grid = ChartGrid([0, 0], unit: 100);
      expect(grid.ticks.first, 0);
      expect(grid.ticks.last, greaterThan(0));
    });

    test('names the first days of months that are not at its ends', () {
      final days = [for (var day = '2026-12-22'; day != '2027-03-23'; day = addDays(day, 1)) day];
      expect([for (final index in monthStarts(days)) days[index]], ['2027-02-01', '2027-03-01']);
      final year = [for (var day = '2026-12-22'; day != '2027-12-23'; day = addDays(day, 1)) day];
      expect(monthStarts(year).length, lessThanOrEqualTo(4));
    });
  });

  group('an answer', () {
    Map<String, dynamic> safe(String reason, String on, int days) => {
      'amount': {'amount': -100, 'currency': 'EGP'},
      'in_accounts': {'amount': 0, 'currency': 'EGP'},
      'goes_out': {'amount': 100, 'currency': 'EGP'},
      'until': {'on': on, 'reason': reason, 'title': null},
      'days': days,
    };

    test('says itself what day it is from', () {
      expect(SafeToSpend.fromJson(safe('income', '2027-01-05', 14)).today, '2026-12-22');
      expect(SafeToSpend.fromJson(safe('month_end', '2026-12-31', 10)).today, '2026-12-22');
      expect(SafeToSpend.fromJson(safe('income', '2027-01-05', 14)).isShort, isTrue);
    });

    test('that is none is a failure, and no zero', () {
      expect(() => SafeToSpend.fromJson({}), throwsFormatException);
      expect(() => Forecast.fromJson({'points': <Object>[]}), throwsFormatException);
      expect(() => ScenarioView.fromJson({}), throwsFormatException);
      expect(() => ForecastSettings.fromJson({}), throwsFormatException);
    });

    test('a scenario keeps what this app does not know, and is only read then', () {
      Scenario of(List<Map<String, dynamic>> changes) =>
          Scenario.fromJson({'id': 'a', 'name': 'b', 'adjustments': changes});
      const unknown = {'type': 'split', 'on': '2027-01-01'};
      const out = {'type': 'leave_out', 'item_id': 'rent'};
      expect(of([out]).only, isA<LeaveOut>());
      expect(of([unknown]).only, isNull);
      expect(of([out, unknown]).only, isNull);
      expect(of([out, unknown]).changes, [out, unknown]);
      final monthly = {
        'type': 'monthly',
        'title': null,
        'direction': 'in',
        'on': '2027-01-01',
        'amount': {'amount': 5, 'currency': 'KWD'},
      };
      expect(of([monthly]).only!.toJson(), monthly);
    });
  });

  group('the words', () {
    test('of a day have the year only when it is far away', () {
      expect(words('en').day('2027-01-05'), '5 Jan');
      expect(words('en').longDay('2027-12-05'), '5 December 2027');
      expect(words('ar').longDay('2027-01-05'), '5 يناير');
      expect(words('en').month('2026-12'), 'December');
      expect(words('en').month('2027-02'), 'February 2027');
    });

    test('say how far away a day is, and not for an old answer', () {
      expect(words('en').dayAndWhen('2026-12-22'), '22 Dec · today');
      expect(words('en').dayAndWhen('2026-12-23'), '23 Dec · tomorrow');
      expect(words('ar').dayAndWhen('2026-12-24'), '24 ديسمبر · بعد يومين');
      expect(words('en', isOld: true).dayAndWhen('2026-12-22'), '22 Dec');
    });

    test('of until when the money lasts', () {
      Until until(String? title, {bool isIncome = true}) => (on: '2027-01-05', isIncome: isIncome, title: title);
      expect(words('en').untilText(until('Salary')), 'until payday on 5 January');
      expect(words('ar').untilText(until('راتب الشركة')), 'حتى راتبك يوم 5 يناير');
      expect(plain(words('en').untilText(until('Flat rent'))), 'until Flat rent on 5 January');
      expect(words('en').untilText(until(null)), 'until your next income on 5 January');
      expect(words('en').untilText(until(null, isIncome: false)), 'until the end of the month');
    });

    test('of the lowest day', () {
      Lowest lowest(String on, {String? title, String? next}) =>
          Lowest(on: on, balance: egp(1), nextIncome: next == null ? null : (on: next, title: title));
      expect(words('en').lowestText(lowest('2027-01-02')), 'on 2 January');
      expect(words('en').lowestText(lowest('2026-12-22')), words('en').strings.t('forecast.lowest.today'));
      expect(words('en', isOld: true).lowestText(lowest('2026-12-22')), 'on 22 December');
      expect(
        words('ar').lowestText(lowest('2027-01-02', title: 'الراتب', next: '2027-01-05')),
        'يوم 2 يناير، قبل راتبك بـ3 أيام',
      );
      expect(
        words('en').lowestText(lowest('2027-01-02', next: '2027-01-03')),
        'on 2 January, the day before your next income',
      );
    });

    test('of what would happen never leave a minus alone', () {
      Outcome outcome(int lowest, int change, {int end = 0, List<String> ignored = const []}) => Outcome(
        lowest: Lowest(on: '2027-01-02', balance: egp(lowest)),
        lowestChange: change,
        endChange: end,
        ignored: ignored,
      );
      final en = words('en');
      expect(
        plain(en.outcomeText(outcome(-300000, -1))),
        'your balance would not be enough: EGP 3,000 short on 2 January',
      );
      expect(en.outcomeText(outcome(100000, -5)), contains('fall to'));
      expect(
        en.outcomeText(outcome(100000, 5)),
        en.strings.t('planning.outcome.better', {'amount': en.format.format(egp(100000))}),
      );
      expect(en.outcomeText(outcome(100000, 0, end: -4)), contains('stays'));
      expect(en.outcomeText(outcome(100000, 0)), en.strings.t('planning.outcome.nothing'));
      // All of it does nothing: only why. The same reason once.
      expect(en.outcomeLines(outcome(1, 0, ignored: ['item_missing', 'item_missing']), size: 2), [
        en.strings.t('planning.ignored.item_missing'),
      ]);
      expect(en.outcomeLines(outcome(1, 0, ignored: ['new_reason']), size: 2), hasLength(1));
    });
  });
}
