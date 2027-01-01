import 'dart:async';

import 'package:flutter/semantics.dart' show SemanticsFlag;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/calendar/calendar_feature.dart';
import 'package:malyaty/features/calendar/domain/calendar.dart';
import 'package:malyaty/features/forecast/forecast_feature.dart' show addMonths;
import 'package:malyaty/features/transactions/transactions_feature.dart' show OfflineNotice, transactionChangesProvider;

import '../forecast/support.dart';

const route = 'GET /calendar';

/// The days money comes and goes.
void main() {
  (String, String) asked(PlannedHarness h) {
    final query = h.api.sent(route).last.url.queryParameters;
    return (query['from']!, query['to']!);
  }

  test('the weeks go from Saturday to Friday, with the days beside the month', () {
    final december = weeksOf('2026-12');
    expect((december.first.first, december.last.last), ('2026-11-28', '2027-01-01'));
    expect(december, hasLength(5));
    // A month that begins on a Saturday and fills its weeks.
    expect(weeksOf('2027-05').first.first, '2027-05-01');
    for (var month = '2026-01', at = 0; at < 24; at++, month = addMonths(month, 1)) {
      final days = [for (final week in weeksOf(month)) ...week];
      expect(days.toSet(), hasLength(days.length));
      expect(DateTime.parse(days.first).weekday, DateTime.saturday);
      expect(days.where((day) => day.startsWith(month)), hasLength(int.parse(daysOf(month).to.substring(8))));
    }
  });

  for (final language in ['ar', 'en']) {
    testWidgets('this month: what is still to come, the days, and what is next ($language)', (tester) async {
      final h = PlannedHarness(language: language);
      await h.start(tester, openCalendar);
      expect(asked(h), ('2026-12-01', '2026-12-31'));
      expect(inside('month', h.s('month.12')), findsOneWidget);
      await scrollTo(tester, byKey('still-out'));
      expect(inside('still-out', '12,350'), findsOneWidget);
      // Nothing comes in: no plus before a zero.
      expect(inside('still-in', '+'), findsNothing);
      await scrollTo(tester, byKey('day-list'));
      expect(inside('day-list', h.s('calendar.next')), findsOneWidget);
      await scrollTo(tester, find.text('الكهرباء'));
      // What was recorded before today is not next.
      expect(find.text('بنزين'), findsNothing);
      await tapText(tester, h.s('calendar.whole_month'));
      await scrollTo(tester, find.text('بنزين'));
      expect(find.text(h.s('forecast.movement.done.out')), findsWidgets);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a day shows what is on it, and once more the list from before', (tester) async {
    final semantics = tester.ensureSemantics();
    final h = PlannedHarness(language: 'en');
    await h.start(tester, openCalendar);
    await scrollTo(tester, byKey('day-2026-12-25'));
    final node = tester.getSemantics(byKey('day-2026-12-25'));
    expect(node.label, 'Friday, 25 December: 1 entry');
    // ignore: deprecated_member_use
    expect(node.hasFlag(SemanticsFlag.isButton), isTrue);
    await tester.tap(byKey('day-2026-12-25'));
    await tester.pumpAndSettle();
    // On a low screen the list comes up by itself.
    expect(tester.getTopLeft(byKey('day-list')).dy, lessThan(640));
    expect(inside('day-list', 'Friday, 25 December'), findsOneWidget);
    expect(find.text('الإيجار'), findsNothing);
    await tapKey(tester, 'day-2026-12-25');
    expect(inside('day-list', 'Next'), findsOneWidget);
    // A day with nothing is no button.
    expect(byKey('day-2026-12-24'), findsNothing);
    semantics.dispose();
  });

  testWidgets('a row leads to its record', (tester) async {
    final h = PlannedHarness();
    await h.start(tester, openCalendar);
    await tapText(tester, 'الإيجار');
    expect(h.api.sent('GET /scheduled-items/rent'), isNotEmpty);
  });

  group('the months', () {
    testWidgets('go back and forward, with the way to this one', (tester) async {
      final h = PlannedHarness(language: 'en');
      await h.start(tester, openCalendar);
      expect(byKey('month-now'), findsNothing);
      await tapKey(tester, 'month-after');
      expect(asked(h), ('2027-01-01', '2027-01-31'));
      await scrollTo(tester, byKey('still-in'));
      expect(inside('still-in', '+22,000'), findsOneWidget);
      await scrollTo(tester, byKey('day-list'));
      expect(inside('day-list', h.s('calendar.days_of', {'month': 'January 2027'})), findsOneWidget);
      await tapKey(tester, 'month-now');
      await tapKey(tester, 'month-before');
      expect(asked(h), ('2026-11-01', '2026-11-30'));
      // A month that has passed has nothing to come.
      expect(byKey('still-in'), findsNothing);
      await scrollTo(tester, byKey('month-grid'));
    });

    testWidgets('end a year ahead', (tester) async {
      final h = PlannedHarness();
      await h.start(tester, openCalendar);
      for (var month = 0; month < 12; month++) {
        await tapKey(tester, 'month-after');
      }
      expect(asked(h).$1, '2027-12-01');
      expect(byKey('month-after'), findsNothing);
    });

    for (final (language, toNext) in [('en', -300.0), ('ar', 300.0)]) {
      testWidgets('follow a swipe in the direction of reading ($language)', (tester) async {
        final h = PlannedHarness(language: language);
        await h.start(tester, openCalendar, small: false);
        await tester.fling(byKey('month-grid'), Offset(toNext, 0), 1000);
        await tester.pumpAndSettle();
        expect(asked(h).$1, '2027-01-01');
        await tester.fling(byKey('month-grid'), Offset(-toNext, 0), 1000);
        await tester.pumpAndSettle();
        expect(inside('month', h.s('month.12')), findsOneWidget);
      });
    }

    testWidgets('this month is the one in the workspace, not the one on the phone', (tester) async {
      // New Year's Eve on the phone, and the new year where the workspace is.
      final h = PlannedHarness(language: 'en')
        ..now = DateTime.utc(2026, 12, 31, 12)
        ..day = '2027-01-01';
      await h.start(tester, openCalendar);
      expect(asked(h).$1, '2027-01-01');
      expect(inside('month', 'January'), findsOneWidget);
      expect(byKey('month-now'), findsNothing);
      await scrollTo(tester, byKey('day-list'));
      expect(inside('day-list', 'Next'), findsOneWidget);
    });
  });

  testWidgets('it opens at a day, also one with nothing on it', (tester) async {
    final h = PlannedHarness(language: 'en');
    await h.start(tester, (context) => openCalendar(context, day: '2027-01-02'));
    expect(asked(h).$1, '2027-01-01');
    await scrollTo(tester, byKey('day-list'));
    expect(inside('day-list', 'Saturday, 2 January'), findsOneWidget);
    expect(find.text('بطاقة المشتريات'), findsOneWidget);
    await goBack(tester);
    unawaited(openCalendar(tester.element(byKey('safe-label')), day: '2027-01-03'));
    await tester.pumpAndSettle();
    await scrollTo(tester, byKey('day-list'));
    expect(find.text(h.s('calendar.day_empty')), findsOneWidget);
  });

  testWidgets('a day with more than five says so, and leads to what was recorded', (tester) async {
    final h = PlannedHarness(language: 'en')
      ..recorded = [for (var at = 0; at < 8; at++) recordedJson('r$at', 'قهوة $at', '2026-12-10', -5000)]
      ..movements = [
        for (var at = 0; at < 7; at++)
          movementJson(
            '2026-12-30',
            -5000,
            group: 'bills',
            kind: 'subscription',
            title: 'شيء $at',
            record: ('x', 'f$at'),
          ),
      ];
    await h.start(tester, openCalendar);
    await tapKey(tester, 'day-2026-12-30');
    await scrollTo(tester, byKey('more-2026-12-30'));
    expect(inside('more-2026-12-30', h.s('calendar.day_more', {'count': 2})), findsOneWidget);
    // What is to come stands nowhere else.
    expect(inside('more-2026-12-30', h.s('calendar.day_see')), findsNothing);
    await tapKey(tester, 'day-2026-12-10');
    await scrollTo(tester, byKey('more-2026-12-10'));
    await tapText(tester, h.s('calendar.day_see'));
    final query = h.api.sent('GET /transactions').last.url.queryParameters;
    expect(query.values.where((value) => value == '2026-12-10'), hasLength(2));
  });

  group('a month with nothing', () {
    testWidgets('offers to add what repeats', (tester) async {
      final h = PlannedHarness()
        ..movements = []
        ..recorded = [];
      await h.start(tester, openCalendar);
      await scrollTo(tester, find.text(t('calendar.add')));
      expect(byKey('still-in'), findsNothing);
    });

    testWidgets('gives a viewer no advice that they cannot follow', (tester) async {
      final h = PlannedHarness(permissions: aheadViewerRights)
        ..movements = []
        ..recorded = [];
      await h.start(tester, openCalendar);
      await scrollTo(tester, find.text(t('calendar.empty_viewer', params: {'month': t('month.12')})));
      expect(find.text(t('calendar.add')), findsNothing);
      expect(byKey('to-phone'), findsNothing);
    });
  });

  testWidgets('when the rest of the month is done it says so', (tester) async {
    final h = PlannedHarness()..movements = [];
    await h.start(tester, openCalendar);
    await scrollTo(tester, find.text(t('calendar.rest_done')));
    await tapText(tester, t('calendar.whole_month'));
    await scrollTo(tester, find.text('بنزين'));
  });

  testWidgets('without the forecast and everything else beside it the calendar works', (tester) async {
    final h = PlannedHarness(language: 'en', permissions: const ['calendar.view']);
    await h.start(tester, openCalendar);
    await scrollTo(tester, find.text('الإيجار'));
    await tester.tap(find.text('الإيجار'));
    await tester.pumpAndSettle();
    // It leads nowhere, and everything has its name.
    expect(byKey('month-grid'), findsOneWidget);
    expect(find.textContaining('forecast.'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('who may not see it reads why, and nothing is asked', (tester) async {
    final h = PlannedHarness(permissions: const ['accounts.view']);
    await h.start(tester, openCalendar);
    expect(find.text(t('error.forbidden')), findsOneWidget);
    expect(h.api.sent(route), isEmpty);
  });

  testWidgets('hidden balances hide the amounts here', (tester) async {
    final h = PlannedHarness()..hideBalances();
    await h.start(tester, openCalendar);
    for (final amount in ['12,350', '9,000']) {
      expect(find.textContaining(amount, findRichText: true), findsNothing);
    }
  });

  testWidgets('currencies without a rate are named', (tester) async {
    final h = PlannedHarness()..missing = ['USD'];
    await h.start(tester, openCalendar);
    await scrollTo(tester, byKey('calendar-missing'));
  });

  testWidgets('an error can be tried again, and is no empty month', (tester) async {
    final h = PlannedHarness();
    h.api.fails(route, 500, 'server_error');
    await h.start(tester, openCalendar);
    expect(byKey('month-grid'), findsNothing);
    expect(find.text(t('calendar.add')), findsNothing);
    h.api.on(route, (_) => FakeApi.jsonResponse({'data': h.calendar('2026-12-01', '2026-12-31', true)}));
    await tapText(tester, t('common.try_again'));
    expect(byKey('month-grid'), findsOneWidget);
  });

  testWidgets('without a connection this month is there from before, and another one is no empty month', (
    tester,
  ) async {
    final semantics = tester.ensureSemantics();
    final h = PlannedHarness(language: 'en');
    await h.start(tester, openCalendar);
    h.api.offline = true;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await scrollTo(tester, find.byType(OfflineNotice));
    expect(byKey('month-grid'), findsOneWidget);
    await tapKey(tester, 'month-after');
    expect(byKey('month-grid'), findsNothing);
    expect(find.text(h.s('calendar.add')), findsNothing);
    expect(find.text(h.s('common.try_again')), findsOneWidget);
    semantics.dispose();
  });

  testWidgets('a refusal is not covered by what was kept', (tester) async {
    final h = PlannedHarness();
    await h.start(tester, openCalendar);
    h.api.fails(route, 403, 'forbidden', message: 'لا يمكنك.');
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('month-grid'), findsNothing);
    expect(find.text('لا يمكنك.'), findsOneWidget);
  });

  testWidgets('a write elsewhere asks again', (tester) async {
    final h = PlannedHarness();
    await h.start(tester, openCalendar);
    h.recorded = [...h.recorded, recordedJson('new', 'كتاب', today, -20000)];
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await scrollTo(tester, find.text('كتاب'));
  });

  testWidgets('another workspace closes a page that was opened, and a late answer says nothing', (tester) async {
    final h = PlannedHarness();
    final late = Completer<http.Response>();
    await h.pump(tester, small: true);
    h.api.on(
      route,
      (request) => h.isHome(request)
          ? late.future
          : FakeApi.jsonResponse({'data': h.calendar('2026-12-01', '2026-12-31', false)}),
    );
    unawaited(openCalendar(tester.element(byKey('safe-label'))));
    await tester.pump(const Duration(seconds: 1));
    h.switchWorkspace('01WSSHOP');
    await tester.pump();
    late.complete(FakeApi.jsonResponse({'data': h.calendar('2026-12-01', '2026-12-31', true)}));
    await tester.pumpAndSettle();
    expect(byKey('month'), findsNothing);
    expect(find.text('الإيجار'), findsNothing);
  });

  group('on the home page', () {
    testWidgets('"Coming up" leads here', (tester) async {
      final h = PlannedHarness();
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('upcoming'));
      await tapVisible(tester, find.descendant(of: byKey('upcoming'), matching: find.text(t('calendar.title'))));
      expect(byKey('month-grid'), findsOneWidget);
    });

    testWidgets('and not while the calendar is off', (tester) async {
      final h = PlannedHarness(permissions: [...aheadRights.where((right) => !right.startsWith('calendar'))]);
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('upcoming'));
      expect(find.descendant(of: byKey('upcoming'), matching: find.text(t('calendar.title'))), findsNothing);
      expect(find.descendant(of: byKey('upcoming'), matching: find.text(t('scheduled.widget.all'))), findsOneWidget);
    });
  });
}
