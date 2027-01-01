import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/budgets/budgets_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart' show SizedBox;

import 'support.dart';

/// The home widget `budgets`.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('what may still be spent, and what is closest to its end ($language)', (tester) async {
      final h = BudgetHarness(language: language);
      await h.pump(tester, small: true);
      expect(inside('home-budget-left', '2,580'), findsWidgets);
      expect(inside('home-budget-left', '258'), findsWidgets);
      await scrollTo(tester, byKey('home-budget-project-shop'));
      expect(inside('home-budget-project-shop', 'متجر النور'), findsOneWidget);
      expect(inside('home-budget-category-home', language == 'ar' ? 'زيادة' : 'over'), findsOneWidget);
      await scrollTo(tester, find.text(h.s('budgets.see_all')));
      await tapText(tester, h.s('budgets.see_all'));
      expect(byKey('budget-figure'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('of the income, where the savings are never a warning ($language)', (tester) async {
      final h = BudgetHarness(language: language, mode: 'percentage')..setAside = 440000;
      await h.pump(tester, small: true);
      expect(inside('home-budget-left', h.s('budgets.widget.left_income')), findsOneWidget);
      await scrollTo(tester, byKey('home-budget-group-savings'));
      expect(inside('home-budget-group-savings', h.s('budgets.percent.saved')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('more than the limits is said, without a number for each day', (tester) async {
    final h = BudgetHarness()..spent = {'food': 900000};
    await h.pump(tester, small: true);
    expect(inside('home-budget-left', t('budgets.limits.over')), findsOneWidget);
    expect(inside('home-budget-left', '1,000'), findsOneWidget);
  });

  testWidgets('no plan yet: whoever may chooses one', (tester) async {
    final h = BudgetHarness(mode: 'none')..budgets = [];
    await h.pump(tester, small: true);
    expect(find.text(t('budgets.widget.empty')), findsOneWidget);
    await tapText(tester, t('budgets.start'));
    expect(byKey('plan-save'), findsOneWidget);
  });

  testWidgets('a viewer is offered nothing to choose', (tester) async {
    final h = BudgetHarness(mode: 'none', permissions: planViewerRights)..budgets = [];
    await h.pump(tester, small: true);
    expect(find.text(t('budgets.empty_member')), findsOneWidget);
    expect(find.text(t('budgets.start')), findsNothing);
  });

  testWidgets('a way without limits yet says so, and a cost center is left out', (tester) async {
    final h = BudgetHarness()..budgets = [];
    await h.pump(tester, small: true);
    expect(find.text(t('budgets.widget.no_rows')), findsOneWidget);
    h.api.json('GET /dashboard', {
      'widgets': [
        {
          'key': 'budgets',
          'data': {
            'month': thisMonth,
            'mode': 'none',
            'days_left': 10,
            'total': null,
            'per_day': null,
            'rows': [
              {...usageJson(100, 50), 'type': 'cost_center', 'id': 'c', 'category': null},
              {...usageJson(100, 50), 'type': 'project', 'id': 'shop', 'category': null},
            ],
          },
        },
      ],
    });
    h.container.read(budgetChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('home-budget-project-shop'), findsOneWidget);
    expect(byKey('home-budget-costCenter-c'), findsNothing, reason: 'there are no cost centers here');
    expect(find.text(t('budgets.projects.unnamed')), findsNothing);
  });

  testWidgets('it follows a transaction, fails and comes again, and hides when the API has nothing', (tester) async {
    final h = BudgetHarness();
    h.api.fails('GET /dashboard', 500, 'server_error');
    await h.pump(tester, small: true);
    h.api.on('GET /dashboard', (request) => FakeApi.jsonResponse({'widgets': h.widgetsOf(request)}));
    await tapText(tester, t('common.try_again'));
    expect(inside('home-budget-left', '2,580'), findsWidgets);
    h.spent['food'] = 330000;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(inside('home-budget-left', '2,480'), findsWidgets);
    h.api.json('GET /dashboard', {
      'widgets': [
        {'key': 'budgets', 'data': null},
      ],
    });
    h.container.read(budgetChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('budgets-widget'), findsNothing);
  });

  testWidgets('without the projects their limits are not among them', (tester) async {
    final rights = [...planRights.where((it) => !it.startsWith('projects.'))];
    final h = BudgetHarness(permissions: rights);
    await h.pump(tester, small: true);
    expect(byKey('home-budget-project-shop'), findsNothing);
    expect(byKey('home-budget-category-food'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());

    final bare = BudgetHarness(permissions: rights, mode: 'none');
    await bare.pump(tester, small: true);
    expect(byKey('home-budget-project-shop'), findsNothing);
    expect(find.text(t('budgets.widget.empty')), findsOneWidget);
  });
}
