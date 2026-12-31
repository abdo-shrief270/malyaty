import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:malyaty/features/time_tracking/time_tracking_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const route = 'GET /time-entries';

Future<TimeHarness> openWeek(
  WidgetTester tester, {
  String language = 'ar',
  List<String> permissions = allTimeRights,
  void Function(TimeHarness h)? prepare,
}) async {
  final h = TimeHarness(language: language, permissions: permissions);
  prepare?.call(h);
  await h.pump(tester, small: true);
  await tester.tap(byKey('nav-time'));
  await tester.pumpAndSettle();
  return h;
}

/// The `time` entry of the navigation, and the time on one project.
void main() {
  Future<void> pull(WidgetTester tester) async {
    await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 3000), 5000);
    await tester.pumpAndSettle();
    await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 500), 1500);
    await tester.pumpAndSettle();
  }

  for (final language in ['ar', 'en']) {
    testWidgets('the week, day by day, and what it adds up to ($language)', (tester) async {
      final h = await openWeek(tester, language: language);
      // From Saturday, as the API counts it.
      final asked = h.api.sent(route).map((request) => request.url.queryParameters);
      expect(asked.map((query) => query['filter[worked_on][from]']).toSet(), {'2026-12-19', '2026-12-01', null});
      String time(int minutes) => duration(h.strings, minutes);
      expect(inside('time-sums', time(675)), findsOneWidget);
      expect(inside('time-sums', time(855)), findsOneWidget);
      // 3 h, 3 h 30 min, 1 h and 2 h that nobody was asked for yet.
      expect(inside('time-sums', time(570)), findsWidgets);
      expect(inside('time-sums', '3,800'), findsOneWidget);
      await scrollTo(tester, byKey('time-t4'));
      expect(inside('day-2026-12-20', h.s('time.weekday.7')), findsOneWidget);
      expect(inside('time-t4', 'INV-0012'), findsOneWidget);
      expect(byKey('time-t5'), findsNothing);
      await scrollTo(tester, byKey('time-t2'));
      expect(inside('day-$today', time(225)), findsOneWidget);
      expect(inside('time-t2', h.s('work.not_paid_for')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('somebody else is named, oneself is not', (tester) async {
    await openWeek(tester);
    await scrollTo(tester, byKey('time-t3'));
    expect(inside('time-t3', 'كريم فؤاد'), findsOneWidget);
    expect(inside('time-t3', t('time.of_project.no_note')), findsOneWidget);
    expect(inside('time-t1', 'Sara Adel'), findsNothing);
  });

  testWidgets('the week before and back again', (tester) async {
    final h = await openWeek(tester);
    expect(byKey('week-after'), findsNothing);
    await tapKey(tester, 'week-before');
    expect(h.api.sent(route).last.url.queryParameters['filter[worked_on][to]'], '2026-12-18');
    await scrollTo(tester, byKey('time-t5'));
    await tapKey(tester, 'week-after');
    expect(inside('time-week', t('time.this_week')), findsOneWidget);
    await scrollTo(tester, byKey('time-t1'));
  });

  testWidgets('a week without time says so', (tester) async {
    await openWeek(tester, prepare: (h) => h.times = []);
    expect(find.text(t('time.empty_week')), findsOneWidget);
    expect(byKey('time-invoice'), findsNothing);
  });

  testWidgets('a day that goes on over the page names no sum yet', (tester) async {
    await openWeek(tester, prepare: (h) => h.timesAtOnce = 1);
    await scrollTo(tester, byKey('time-t1'));
    // Only of the entry itself.
    expect(inside('day-$today', duration(TimeHarness().strings, 180)), findsOneWidget);
    await tapText(tester, t('common.show_more'));
    expect(byKey('time-t2'), findsOneWidget);
  });

  testWidgets('a viewer reads it and changes nothing', (tester) async {
    await openWeek(tester, permissions: timeViewerRights);
    expect(byKey('time-add'), findsNothing);
    expect(byKey('time-invoice'), findsNothing);
    expect(inside('time-sums', t('time.not_invoiced')), findsNothing);
    await tapKey(tester, 'time-t1');
    expect(byKey('time-save'), findsNothing);
  });

  testWidgets('it is loading, fails, and comes when it is tried again', (tester) async {
    final h = TimeHarness();
    final answer = Completer<http.Response>();
    h.api.on(route, (_) => answer.future);
    await h.pump(tester, small: true);
    await tester.tap(byKey('nav-time'));
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.bySemanticsLabel(t('common.loading')), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', 'No.'));
    await tester.pumpAndSettle();
    expect(find.text(t('common.try_again')), findsWidgets);
    h.api.on(route, (request) => FakeApi.jsonResponse(h.timePage(request)));
    await pull(tester);
    expect(byKey('time-sums'), findsOneWidget);
    await scrollTo(tester, byKey('time-t1'));
  });

  testWidgets('without a connection the last week stays, and says so', (tester) async {
    final h = await openWeek(tester);
    h.api.offline = true;
    await pull(tester);
    await scrollTo(tester, byKey('time-t1'));
    expect(find.text(t('common.try_again')), findsWidgets);
  });

  testWidgets('without a connection the week that was kept is not shown as the next one', (tester) async {
    final before = await openWeek(tester);
    final h = TimeHarness();
    h.prefs.values.addAll(before.prefs.values);
    h.now = DateTime.utc(2026, 12, 27, 12);
    h.api.fails(route, 500, 'server_error');
    await tester.pumpWidget(const SizedBox());
    await h.pump(tester, small: true);
    await tester.tap(byKey('nav-time'));
    await tester.pumpAndSettle();
    expect(find.textContaining('صفحة الدفع'), findsNothing);
  });

  testWidgets('a refusal hides what the phone kept, and offers nothing', (tester) async {
    final h = await openWeek(tester);
    expect(h.kept, contains('صفحة الدفع'));
    h.api.fails(route, 403, 'module_disabled');
    await pull(tester);
    expect(byKey('time-t1'), findsNothing);
    expect(byKey('time-add'), findsNothing);
    h.api.fails(route, 500, 'server_error');
    await pull(tester);
    expect(find.textContaining('صفحة الدفع'), findsNothing);
    expect(h.kept, isNot(contains('صفحة الدفع')));
  });

  testWidgets('a late answer of the workspace before is not shown in this one', (tester) async {
    final h = await openWeek(tester);
    final late = Completer<http.Response>();
    h.api.on(
      route,
      (request) => h.isHome(request)
          ? late.future
          : FakeApi.jsonResponse({
              'data': <Object>[],
              'meta': {
                'next_cursor': null,
                'totals': <String, Object?>{'minutes': 0},
              },
            }),
    );
    await tapKey(tester, 'week-before');
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    late.complete(
      FakeApi.jsonResponse({
        'data': h.times,
        'meta': {
          'next_cursor': null,
          'totals': {'minutes': 99999},
        },
      }),
    );
    await tester.pumpAndSettle();
    expect(find.textContaining('متجر النور'), findsNothing);
    expect(find.textContaining('1,666'), findsNothing);
  });

  testWidgets('time put on an invoice elsewhere is right here at once', (tester) async {
    final h = await openWeek(tester);
    h.times = [
      for (final time in h.times)
        {
          ...time,
          'is_invoiced': true,
          'can': {'update': false, 'delete': false},
        },
    ];
    h.container.read(timeChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('time-invoice'), findsNothing);
    await scrollTo(tester, byKey('time-t1'));
    expect(inside('time-t1', t('time.invoiced')), findsOneWidget);
  });

  testWidgets('time that is changed or deleted is right here at once, also when the list cannot load', (tester) async {
    final h = await openWeek(tester);
    await tapKey(tester, 'time-t1');
    await fill(tester, 'time-hours', '5');
    h.api.fails(route, 500, 'server_error');
    await tapKey(tester, 'time-save');
    await scrollTo(tester, byKey('time-t1'));
    expect(inside('time-t1', duration(h.strings, 300)), findsOneWidget);
    await waitForMessage(tester);
    await tapKey(tester, 'time-t1');
    await tapKey(tester, 'time-delete');
    await tapText(tester, t('time.remove.action'));
    expect(byKey('time-t1'), findsNothing);
    expect(byKey('time-t2'), findsOneWidget);
  });

  // Invoices ---------------------------------------------------------------------------------------------------

  Future<(TimeHarness, List<String>)> withInvoicing(
    WidgetTester tester, {
    void Function(TimeHarness h)? prepare,
  }) async {
    final h = TimeHarness();
    prepare?.call(h);
    final billed = <String>[];
    await h.pump(tester, small: true);
    h.container
        .read(billWorkProvider.notifier)
        .handIn(
          (context, {required project, milestoneIds = const [], withTime = false}) =>
              billed.add('${project.id} $milestoneIds $withTime'),
        );
    h.container.read(openInvoiceProvider.notifier).handIn((context, id) => billed.add(id));
    await tester.tap(byKey('nav-time'));
    await tester.pumpAndSettle();
    return (h, billed);
  }

  testWidgets('what is not invoiced yet goes on an invoice: of several projects it asks which', (tester) async {
    final (h, billed) = await withInvoicing(tester);
    await tapKey(tester, 'time-invoice');
    // The most first, and only what the client pays for.
    expect(inside('invoice-time-shop', duration(h.strings, 450)), findsOneWidget);
    expect(inside('invoice-time-talks', duration(h.strings, 120)), findsOneWidget);
    await tapKey(tester, 'invoice-time-talks');
    expect(billed, ['talks [] true']);
  });

  testWidgets('of one project it asks nothing', (tester) async {
    final (_, billed) = await withInvoicing(tester, prepare: (h) => h.times = [h.times.first]);
    await tapKey(tester, 'time-invoice');
    expect(billed, ['shop [] true']);
  });

  testWidgets('when it cannot find out which, it says so', (tester) async {
    final (h, billed) = await withInvoicing(tester, prepare: (h) => h.times = [h.times.first]);
    h.api.fails('GET /projects/shop', 500, 'server_error');
    await tapKey(tester, 'time-invoice');
    expect(billed, isEmpty);
    expect(byKey('form-error'), findsOneWidget);
    expect(find.text(t('projects.unsure.act')), findsNothing);
  });

  testWidgets('time on an invoice leads to it', (tester) async {
    final (_, billed) = await withInvoicing(tester);
    await tapKey(tester, 'time-t4');
    expect(billed, ['i7']);
  });

  // On a project -----------------------------------------------------------------------------------------------

  for (final language in ['ar', 'en']) {
    testWidgets('a project shows its newest time, and leads to all of it ($language)', (tester) async {
      final h = TimeHarness(language: language);
      await h.start(tester, (context) => openProject(context, 'shop'));
      await scrollTo(tester, byKey('project-time'));
      await scrollTo(tester, byKey('time-t4'));
      expect(byKey('time-t5'), findsNothing);
      expect(byKey('time-t2'), findsNothing);
      await tapVisible(
        tester,
        find.descendant(of: byKey('project-time'), matching: find.text(h.s('projects.see_all'))),
      );
      expect(find.textContaining('متجر النور'), findsWidgets);
      expect(byKey('week-before'), findsNothing);
      await scrollTo(tester, byKey('time-t5'));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('time is added from a project, and its page follows', (tester) async {
    final h = TimeHarness()..times = [];
    await h.start(tester, (context) => openProject(context, 'talks'));
    expect(find.text(t('time.of_project.empty'), skipOffstage: false), findsOneWidget);
    await tapKey(tester, 'project-add-time');
    expect(inside('time-project', 'استشارات منى'), findsOneWidget);
    await fill(tester, 'time-hours', '2');
    final asked = h.api.sent('GET /projects/talks').length;
    await tapKey(tester, 'time-save');
    expect(h.api.lastBody('POST /time-entries'), {'project_id': 'talks', 'minutes': 120, 'billable': true});
    expect(h.api.sent('GET /projects/talks').length, greaterThan(asked));
    await scrollTo(tester, byKey('time-made1'));
  });

  testWidgets('without the module a project has no time on its page', (tester) async {
    final h = TimeHarness(permissions: workRights);
    await h.start(tester, (context) => openProject(context, 'shop'));
    expect(byKey('project-add-time'), findsNothing);
    await scrollTo(tester, byKey('project-delete'));
    expect(byKey('project-time'), findsNothing);
    expect(h.api.sent(route), isEmpty);
  });

  // The home page ----------------------------------------------------------------------------------------------

  for (final language in ['ar', 'en']) {
    testWidgets('the home page says the hours of the week, and leads there ($language)', (tester) async {
      final h = TimeHarness(language: language);
      await h.pump(tester, small: true);
      expect(inside('time-week-tile', duration(h.strings, 675)), findsOneWidget);
      expect(inside('time-week-tile', duration(h.strings, 570)), findsOneWidget);
      await tapKey(tester, 'time-week-tile');
      expect(byKey('time-sums'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('without invoices the home page says nothing about them', (tester) async {
    final h = TimeHarness(permissions: [...workRights, ...timeRights]);
    await h.pump(tester, small: true);
    expect(inside('time-week-tile', duration(h.strings, 675)), findsOneWidget);
    expect(inside('time-week-tile', duration(h.strings, 570)), findsNothing);
  });

  testWidgets('hours of a week that is over are not kept as the ones of this week', (tester) async {
    final before = TimeHarness();
    await before.pump(tester, small: true);
    final h = TimeHarness();
    h.prefs.values.addAll(before.prefs.values);
    h.now = DateTime.utc(2026, 12, 27, 12);
    h.api.fails('GET /dashboard', 500, 'server_error');
    await tester.pumpWidget(const SizedBox());
    await h.pump(tester, small: true);
    expect(byKey('time-week-tile'), findsNothing);
  });
}
