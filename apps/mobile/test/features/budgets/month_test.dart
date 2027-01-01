import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/budgets/budgets_feature.dart';
import 'package:malyaty/features/categories/categories_feature.dart' show categoriesLoaderProvider, categoriesProvider;
import 'package:malyaty/features/goals/goals_feature.dart' show goalChangesProvider;
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const route = 'GET /budgets/status';

Future<void> openPlan(WidgetTester tester, BudgetHarness h) => h.start(tester, openBudgets);

Future<void> reload(WidgetTester tester, BudgetHarness h) async {
  h.container.read(budgetChangesProvider.notifier).reload();
  await tester.pumpAndSettle();
}

/// The `budgets` entry of the navigation: a month in each of the three ways.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('the limits of this month, what is left and what is over ($language)', (tester) async {
      final h = BudgetHarness(language: language);
      await h.pump(tester, small: true);
      await tester.tap(byKey('nav-budgets'));
      await tester.pumpAndSettle();
      expect(queryOf(h.api.sent(route).first)['month'], isNull, reason: 'the API knows which one runs');
      // 6,000 + 1,500 + 500, less 3,200, 1,720 and 500: groceries count in food.
      expect(inside('budget-figure', h.s('budgets.limits.left_now')), findsOneWidget);
      expect(inside('budget-figure', '2,580'), findsWidgets);
      expect(inside('budget-figure', '258'), findsWidgets, reason: 'a day, for 10 days');
      await scrollTo(tester, byKey('limit-food'));
      expect(inside('limit-food', '2,800'), findsOneWidget);
      await scrollTo(tester, byKey('limit-groceries'));
      expect(inside('limit-groceries', language == 'ar' ? 'الطعام' : 'الطعام'), findsOneWidget, reason: 'inside food');
      await scrollTo(tester, byKey('limit-home'));
      // Said in words, not only in colour.
      expect(inside('limit-home', language == 'ar' ? 'زيادة' : 'over'), findsOneWidget);
      await scrollTo(tester, byKey('limit-fees'));
      expect(inside('limit-fees', h.s('budgets.all_used')), findsOneWidget);
      await scrollTo(tester, byKey('project-limit-web'));
      expect(inside('project-limit-web', 'متجر النور'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('envelopes say what is still to share out and what is left in each ($language)', (tester) async {
      final h = BudgetHarness(language: language, mode: 'envelope')..fromBefore = -20000;
      await openPlan(tester, h);
      expect(inside('budget-figure', h.s('budgets.envelopes.to_share')), findsOneWidget);
      expect(inside('budget-figure', '13,800'), findsWidgets);
      expect(inside('budget-figure', '200'), findsWidgets, reason: 'taken off for the months before');
      await scrollTo(tester, byKey('envelope-home'));
      expect(inside('envelope-home', h.s('budgets.envelopes.over_stays')), findsOneWidget);
      await scrollTo(tester, byKey('without-envelope'));
      expect(inside('without-envelope', '1,350'), findsWidgets);
      expect(tester.takeException(), isNull);
    });

    testWidgets('the income in needs, wants and savings ($language)', (tester) async {
      final h = BudgetHarness(language: language, mode: 'percentage')..unconverted = ['USD'];
      await openPlan(tester, h);
      expect(inside('budget-figure', '22,000'), findsOneWidget);
      await scrollTo(tester, byKey('group-needs'));
      expect(inside('group-needs', '7,300'), findsOneWidget);
      await scrollTo(tester, byKey('group-wants'));
      expect(inside('group-wants', h.s('budgets.over', {'amount': ''}).trim()), findsOneWidget);
      await scrollTo(tester, byKey('your-goals'));
      expect(inside('group-savings', '1,400'), findsOneWidget);
      await scrollTo(tester, byKey('without-group'));
      expect(inside('without-group', h.s('budgets.no_category')), findsOneWidget);
      await scrollTo(tester, byKey('project-limits'));
      expect(tester.takeException(), isNull);
    });

    testWidgets('no plan yet says what one is for ($language)', (tester) async {
      final h = BudgetHarness(language: language, mode: 'none')..budgets = [];
      await openPlan(tester, h);
      expect(find.text(h.s('budgets.empty')), findsOneWidget);
      expect(byKey('change-plan'), findsNothing);
      await tapText(tester, h.s('budgets.start'));
      expect(byKey('plan-save'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a category leads to what was spent in it this month', (tester) async {
    final h = BudgetHarness();
    await openPlan(tester, h);
    await tapKey(tester, 'limit-food');
    final query = queryOf(h.api.sent('GET /transactions').last);
    expect(query['filter[category_id]'], 'food');
    expect(query['filter[type]'], 'expense');
    expect(query['filter[status]'], 'posted');
    expect((query['filter[occurred_on][from]'], query['filter[occurred_on][to]']), ('2026-12-01', '2026-12-31'));
  });

  testWidgets('a project leads to what was spent on it, over all its days', (tester) async {
    final h = BudgetHarness();
    await openPlan(tester, h);
    await tapKey(tester, 'project-limit-chat');
    final query = queryOf(h.api.sent('GET /transactions').last);
    expect(query['filter[project_id]'], 'talks');
    expect((query['filter[occurred_on][from]'], query['filter[occurred_on][to]']), ('2026-11-15', '2027-02-28'));
  });

  testWidgets('what has no category leads to it too, and the goals are one tap away', (tester) async {
    final h = BudgetHarness(mode: 'percentage');
    h.api.json('GET /goals', {
      'data': <Object>[],
      'meta': {'next_cursor': null},
    });
    await openPlan(tester, h);
    await tapText(tester, t('budgets.percent.your_goals'));
    expect(h.api.sent('GET /goals'), hasLength(1));
    await goBack(tester);
    await tapKey(tester, 'spent-none');
    final query = queryOf(h.api.sent('GET /transactions').last);
    expect(query['filter[uncategorised]'], 'true');
  });

  testWidgets('the months around it: a past one in the way that held then', (tester) async {
    final h = BudgetHarness(mode: 'envelope');
    h.modes[lastMonth] = 'category_limit';
    await openPlan(tester, h);
    await tapKey(tester, 'month-before');
    expect(queryOf(h.api.sent(route).last)['month'], lastMonth);
    expect(byKey('other-way'), findsOneWidget);
    expect(byKey('change-plan'), findsNothing);
    expect(inside('budget-figure', 'نوفمبر 2026'), findsOneWidget);
    await scrollTo(tester, byKey('project-limit-web'));
    expect(byKey('project-limit-add'), findsNothing, reason: 'a past month is only to look at');
    expect(byKey('project-limit-open-web'), findsNothing);
    await tapKey(tester, 'month-now');
    expect(byKey('change-plan'), findsOneWidget);
    expect(byKey('other-way'), findsNothing);
  });

  testWidgets('a month without a plan then leads back to this one', (tester) async {
    final h = BudgetHarness()..budgets = [];
    h.modes[lastMonth] = 'none';
    await openPlan(tester, h);
    expect(find.text(t('budgets.limits.empty')), findsOneWidget);
    await tapKey(tester, 'month-before');
    expect(find.text(t('budgets.none_then', params: {'month': 'نوفمبر 2026'})), findsOneWidget);
    await tapText(tester, t('budgets.month.now'));
    expect(find.text(t('budgets.limits.empty')), findsOneWidget);
  });

  testWidgets('a month to come has nothing spent to look at, and none is more than a year ahead', (tester) async {
    final h = BudgetHarness();
    await openPlan(tester, h);
    await tapKey(tester, 'month-after');
    expect(inside('budget-figure', 'يناير 2027'), findsOneWidget);
    final before = h.api.requests.length;
    await tapKey(tester, 'limit-food');
    expect(h.api.requests, hasLength(before));
    for (var month = 2; month <= 12; month++) {
      await tapKey(tester, 'month-after');
    }
    expect(queryOf(h.api.sent(route).last)['month'], '2027-12');
    expect(byKey('month-after'), findsNothing);
  });

  testWidgets('a viewer sees the plan and changes nothing', (tester) async {
    final h = BudgetHarness(permissions: planViewerRights, mode: 'envelope');
    await openPlan(tester, h);
    expect(byKey('envelope-food'), findsOneWidget);
    expect(byKey('envelope-add-food'), findsNothing);
    expect(byKey('change-plan'), findsNothing);
    await scrollTo(tester, byKey('project-limit-web'));
    expect(byKey('project-limit-open-web'), findsNothing);
    expect(byKey('project-limit-add'), findsNothing);
    h
      ..mode = 'none'
      ..budgets = [];
    await reload(tester, h);
    expect(find.text(t('budgets.empty_member')), findsOneWidget);
    expect(find.text(t('budgets.start')), findsNothing);
  });

  testWidgets('who sees no transactions gets no way to them, and without projects there are none', (tester) async {
    final h = BudgetHarness(permissions: const ['dashboard.view', 'budgets.view']);
    await openPlan(tester, h);
    final before = h.api.requests.length;
    await tapKey(tester, 'limit-food');
    expect(h.api.requests, hasLength(before));
    expect(byKey('project-limits'), findsNothing);
    expect(h.api.sent('GET /projects/shop'), isEmpty);
  });

  testWidgets('in a workspace of several people it says whose money is counted', (tester) async {
    final h = BudgetHarness();
    await openPlan(tester, h);
    await scrollTo(tester, byKey('project-limit-add'));
    expect(byKey('own-numbers'), findsNothing);
    h.members = 2;
    await h.container.read(capabilitiesLoaderProvider.notifier).refresh();
    await tester.pumpAndSettle();
    await scrollTo(tester, byKey('own-numbers'));
  });

  testWidgets('the name of a project that is hidden or could not be asked for', (tester) async {
    final h = BudgetHarness();
    h.api
      ..fails('GET /projects/shop', 404, 'not_found')
      ..fails('GET /projects/talks', 500, 'server_error');
    await openPlan(tester, h);
    await scrollTo(tester, byKey('project-limit-web'));
    expect(inside('project-limit-web', t('budgets.projects.unnamed')), findsOneWidget);
    await scrollTo(tester, find.text(t('budgets.projects.names_failed')));
  });

  testWidgets('it is loading, fails, and comes when it is tried again', (tester) async {
    final h = BudgetHarness();
    final answer = Completer<http.Response>();
    h.api.on(route, (_) => answer.future);
    await h.pump(tester, small: true);
    await tester.tap(byKey('nav-budgets'));
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.bySemanticsLabel(t('common.loading')), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', 'No.'));
    await tester.pumpAndSettle();
    h.api.json(route, {'data': h.status(thisMonth)});
    await tapText(tester, t('common.try_again'));
    expect(byKey('budget-figure'), findsOneWidget);
  });

  testWidgets('without a connection the last plan is there after a restart too, and changes no limit', (tester) async {
    final before = BudgetHarness(mode: 'envelope');
    await openPlan(tester, before);
    before.api.offline = true;
    await reload(tester, before);
    expect(byKey('envelope-food'), findsOneWidget);
    expect(find.text(t('common.try_again')), findsWidgets);

    await tester.pumpWidget(const SizedBox());
    final h = BudgetHarness(mode: 'envelope');
    h.prefs.values.addAll(before.prefs.values);
    h.api.fails(route, 500, 'server_error');
    await openPlan(tester, h);
    expect(byKey('envelope-food'), findsOneWidget);
    await scrollTo(tester, byKey('project-limit-web'));
    expect(byKey('project-limit-open-web'), findsNothing, reason: 'an old answer allows nothing');
    // What was kept is of one month only.
    await tapKey(tester, 'month-after');
    expect(byKey('envelope-food'), findsNothing);
  });

  testWidgets('a refusal hides what the phone kept', (tester) async {
    final h = BudgetHarness();
    await openPlan(tester, h);
    expect(h.kept, contains('limit-food'));
    h.api.fails(route, 403, 'module_disabled');
    await reload(tester, h);
    expect(byKey('budget-figure'), findsNothing);
    expect(byKey('month-before'), findsNothing);
    expect(h.kept, isNot(contains('limit-food')));
    h.api.fails(route, 500, 'server_error');
    await reload(tester, h);
    expect(byKey('budget-figure'), findsNothing);
  });

  testWidgets('a late answer of the workspace before is not shown in this one', (tester) async {
    final h = BudgetHarness();
    await h.pump(tester, small: true);
    await tester.tap(byKey('nav-budgets'));
    await tester.pumpAndSettle();
    final late = Completer<http.Response>();
    final there = h.status(thisMonth);
    h.api.on(
      route,
      (request) => h.isHome(request)
          ? late.future
          : FakeApi.jsonResponse({
              'data': {...there, 'mode': 'none', 'total': null, 'budgets': <Object>[]},
            }),
    );
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pump(const Duration(milliseconds: 100));
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    late.complete(FakeApi.jsonResponse({'data': there}));
    await tester.pumpAndSettle();
    expect(byKey('limit-food'), findsNothing);
  });

  testWidgets('a late answer of another month is not shown in this one', (tester) async {
    final h = BudgetHarness();
    await openPlan(tester, h);
    final late = Completer<http.Response>();
    h.api.on(
      route,
      (request) =>
          queryOf(request)['month'] == lastMonth ? late.future : FakeApi.jsonResponse({'data': h.status(thisMonth)}),
    );
    await tester.tap(byKey('month-before'));
    await tester.pump(const Duration(milliseconds: 100));
    await tester.tap(byKey('month-after'));
    await tester.pump(const Duration(milliseconds: 100));
    h.spent['food'] = 1;
    late.complete(FakeApi.jsonResponse({'data': h.status(lastMonth)}));
    await tester.pumpAndSettle();
    expect(inside('budget-figure', t('budgets.limits.left_now')), findsOneWidget);
  });

  testWidgets('the numbers follow a transaction, a goal, a category and the way somebody else chose', (tester) async {
    final h = BudgetHarness();
    await openPlan(tester, h);
    await scrollTo(tester, byKey('limit-food'));
    h.spent['food'] = 400000;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(inside('limit-food', '2,000'), findsOneWidget);

    var asked = h.api.sent(route).length;
    h.container.read(goalChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(h.api.sent(route), hasLength(asked + 1));

    // Something else has the categories loaded.
    h.container.listen(categoriesProvider, (_, _) {});
    await tester.pumpAndSettle();
    asked = h.api.sent(route).length;
    h.categoriesNow = [
      for (final category in h.categoriesNow) category['id'] == 'food' ? {...category, 'name': 'أكل البيت'} : category,
    ];
    h.budgets = [h.limit('food', 600000)];
    h.container.invalidate(categoriesLoaderProvider);
    await tester.pumpAndSettle();
    expect(h.api.sent(route), hasLength(asked + 1));
    expect(inside('limit-food', 'أكل البيت'), findsOneWidget);

    h.mode = 'envelope';
    await h.container.read(capabilitiesLoaderProvider.notifier).refresh();
    await tester.pumpAndSettle();
    expect(byKey('envelope-food'), findsOneWidget);
  });

  testWidgets('hidden amounts stay hidden in every sentence', (tester) async {
    final h = BudgetHarness()..hideBalances();
    await openPlan(tester, h);
    expect(find.textContaining('2,580', findRichText: true), findsNothing);
    expect(find.textContaining('258', findRichText: true), findsNothing);
    expect(find.textContaining('8,000', findRichText: true), findsNothing);
  });

  testWidgets('the month that runs is the one of the workspace, not of the phone', (tester) async {
    final h = BudgetHarness();
    h.api.on(route, (request) => FakeApi.jsonResponse({'data': h.status(queryOf(request)['month'] ?? '2027-01')}));
    await openPlan(tester, h);
    expect(queryOf(h.api.sent(route).first)['month'], isNull);
    expect(find.text('يناير 2027'), findsWidgets);
    expect(byKey('month-now'), findsNothing);
    expect(byKey('change-plan'), findsOneWidget);
    await tapKey(tester, 'month-before');
    expect(queryOf(h.api.sent(route).last)['month'], thisMonth);
    expect(byKey('change-plan'), findsNothing);
    await tapKey(tester, 'month-after');
    expect(byKey('change-plan'), findsOneWidget);
  });

  testWidgets('without a connection a month that is over is not shown as the one that runs', (tester) async {
    for (final (month, shows) in [(thisMonth, true), (lastMonth, false)]) {
      final before = BudgetHarness();
      before.api.on(route, (_) => FakeApi.jsonResponse({'data': before.status(month)}));
      await openPlan(tester, before);
      await tester.pumpWidget(const SizedBox());
      final h = BudgetHarness();
      h.prefs.values.addAll(before.prefs.values);
      h.api.fails(route, 500, 'server_error');
      await openPlan(tester, h);
      expect(byKey('limit-food'), shows ? findsOneWidget : findsNothing);
      await tester.pumpWidget(const SizedBox());
    }
  });
}
