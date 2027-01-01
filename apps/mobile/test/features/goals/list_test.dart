import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const route = 'GET /goals';

Future<void> openGoalList(WidgetTester tester, GoalHarness h) async {
  await h.pump(tester, small: true);
  await tester.tap(byKey('nav-goals'));
  await tester.pumpAndSettle();
}

Future<void> pull(WidgetTester tester) async {
  await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 3000), 5000);
  await tester.pumpAndSettle();
  await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 500), 1500);
  await tester.pumpAndSettle();
}

/// The `goals` entry of the navigation.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('how far each goal is, and what gets there ($language)', (tester) async {
      final h = GoalHarness(language: language);
      await openGoalList(tester, h);
      expect(h.api.sent(route).last.url.queryParameters['filter[status]'], 'active,reached');
      expect(inside('goal-aswan', '15,000'), findsWidgets);
      expect(inside('goal-aswan', '24,000'), findsOneWidget);
      // 9,000 over this month and five more.
      expect(inside('goal-aswan', '1,500'), findsOneWidget);
      await scrollTo(tester, byKey('goal-hard'));
      expect(inside('goal-hard', h.s('goals.reached')), findsOneWidget);
      expect(byKey('put-aside-hard'), findsNothing, reason: 'nothing is missing');
      expect(byKey('goal-bike'), findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a day that has passed is said, and a goal without one has no month to count', (tester) async {
    final h = GoalHarness()
      ..goals = [
        goalJson('late', 'العيد', day: '2026-12-01'),
        goalJson('soon', 'هدية', day: '2026-12-30'),
        goalJson('open', 'يومًا ما'),
      ];
    await openGoalList(tester, h);
    expect(inside('goal-late', 'مضى التاريخ'), findsOneWidget);
    await scrollTo(tester, byKey('goal-soon'));
    expect(inside('goal-soon', 'هذا الشهر'), findsOneWidget);
    await scrollTo(tester, byKey('goal-open'));
    expect(inside('goal-open', t('goals.no_day')), findsOneWidget);
  });

  testWidgets('the archive has a page of its own', (tester) async {
    final h = GoalHarness();
    await openGoalList(tester, h);
    await tapKey(tester, 'goals-archive');
    expect(h.api.sent(route).last.url.queryParameters['filter[status]'], 'archived');
    expect(byKey('goal-bike'), findsOneWidget);
    expect(byKey('put-aside-bike'), findsNothing);
    expect(byKey('goals-add').hitTestable(), findsNothing);
  });

  testWidgets('nothing yet says what a goal is for, and leads to the form', (tester) async {
    final h = GoalHarness()..goals = [];
    await openGoalList(tester, h);
    expect(find.text(t('goals.empty')), findsOneWidget);
    await tapKey(tester, 'goals-archive');
    expect(find.text(t('goals.archive.empty')), findsOneWidget);
    await goBack(tester);
    await tapKey(tester, 'goals-add');
    expect(byKey('goal-name'), findsOneWidget);
  });

  testWidgets('a viewer sees them and puts nothing aside', (tester) async {
    final h = GoalHarness(permissions: savingViewerRights);
    await openGoalList(tester, h);
    expect(byKey('goal-aswan'), findsOneWidget);
    expect(byKey('put-aside-aswan'), findsNothing);
    expect(byKey('goals-add'), findsNothing);
    h.goals = [];
    await pull(tester);
    expect(find.text(t('goals.empty_viewer')), findsOneWidget);
  });

  testWidgets('it is loading, fails, and comes when it is tried again', (tester) async {
    final h = GoalHarness();
    final answer = Completer<http.Response>();
    h.api.on(route, (_) => answer.future);
    await h.pump(tester, small: true);
    await tester.tap(byKey('nav-goals'));
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.bySemanticsLabel(t('common.loading')), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', 'No.'));
    await tester.pumpAndSettle();
    h.api.on(route, (request) => FakeApi.jsonResponse(h.goalPage(request)));
    await tapText(tester, t('common.try_again'));
    expect(byKey('goal-aswan'), findsOneWidget);
  });

  testWidgets('the next page comes when it is asked for', (tester) async {
    final h = GoalHarness()..goalsAtOnce = 1;
    await openGoalList(tester, h);
    expect(byKey('goal-laptop'), findsNothing);
    await tapText(tester, t('common.show_more'));
    expect(byKey('goal-laptop'), findsOneWidget);
    expect(h.api.sent(route).last.url.queryParameters['cursor'], '1');
  });

  testWidgets('without a connection the last list is there after a restart too, and offers nothing to do', (
    tester,
  ) async {
    final before = GoalHarness();
    await openGoalList(tester, before);
    expect(before.kept, contains('رحلة أسوان'));
    before.api.offline = true;
    await pull(tester);
    expect(byKey('goal-aswan'), findsOneWidget);
    expect(find.text(t('common.try_again')), findsWidgets);

    await tester.pumpWidget(const SizedBox());
    final h = GoalHarness();
    h.prefs.values.addAll(before.prefs.values);
    h.api.fails(route, 500, 'server_error');
    await openGoalList(tester, h);
    expect(byKey('goal-aswan'), findsOneWidget);
    expect(byKey('put-aside-aswan'), findsNothing, reason: 'an old answer allows nothing');
  });

  testWidgets('a refusal hides what the phone kept, and offers nothing', (tester) async {
    final h = GoalHarness();
    await openGoalList(tester, h);
    h.api.fails(route, 403, 'module_disabled');
    await pull(tester);
    expect(byKey('goal-aswan'), findsNothing);
    expect(byKey('goals-add'), findsNothing);
    h.api.fails(route, 500, 'server_error');
    await pull(tester);
    expect(byKey('goal-aswan'), findsNothing);
  });

  testWidgets('a late answer of the workspace before is not shown in this one', (tester) async {
    final h = GoalHarness();
    await openGoalList(tester, h);
    final late = Completer<http.Response>();
    h.api.on(
      route,
      (request) => h.isHome(request)
          ? late.future
          : FakeApi.jsonResponse({
              'data': <Object>[],
              'meta': {'next_cursor': null},
            }),
    );
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pump(const Duration(milliseconds: 100));
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    late.complete(
      FakeApi.jsonResponse({
        'data': h.goals,
        'meta': {'next_cursor': null},
      }),
    );
    await tester.pumpAndSettle();
    expect(find.textContaining('رحلة أسوان'), findsNothing);
  });

  testWidgets('a transaction that is cancelled elsewhere changes what is saved here', (tester) async {
    final h = GoalHarness();
    await openGoalList(tester, h);
    h.changeGoal('aswan', goalJson('aswan', 'رحلة أسوان', saved: 1150000, day: '2027-05-31'));
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(inside('goal-aswan', '11,500'), findsWidgets);
  });
}
