import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/budgets/budgets_feature.dart';
import 'package:malyaty/features/cost_centers/cost_centers_feature.dart' show costCenterChangesProvider;
import 'package:malyaty/features/transactions/transactions_feature.dart' show PickRow;

import '../cost_centers/support.dart' show assetJson;
import 'support.dart';

const route = 'POST /budgets';
const carRights = [...planRights, 'cost_centers.view'];

/// A workspace with a car and a flat beside its projects.
BudgetHarness withCars({
  String language = 'ar',
  List<String> permissions = carRights,
  List<Map<String, dynamic>> Function(BudgetHarness h)? budgets,
}) {
  final h = BudgetHarness(language: language, mode: 'envelope', permissions: permissions);
  h.budgets = budgets?.call(h) ?? [];
  final assets = [assetJson('car', 'سيارة العائلة'), assetJson('flat', 'شقة المعادي', type: 'property')];
  h.api.json('GET /cost-centers', {
    'data': assets,
    'meta': {'next_cursor': null},
  });
  for (final asset in assets) {
    h.api.json('GET /cost-centers/${asset['id']}', {'data': asset});
  }
  return h;
}

/// Limits for cars and other things.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('a limit for the car, beside those for projects ($language)', (tester) async {
      final h = withCars(language: language);
      await h.start(tester, openBudgets);
      await scrollTo(tester, find.text(h.s('budgets.cost_centers.empty')));
      await tapKey(tester, 'cost-center-limit-add');
      await tapKey(tester, 'cost-center-limit-save');
      expect(find.text(h.s('budgets.cost_centers.missing')), findsOneWidget);
      await tapKey(tester, 'limit-cost_center');
      await tapKey(tester, 'pick-asset-car');
      expect(find.text(h.s('budgets.cost_centers.missing')), findsNothing);
      expect(tester.widget<PickRow>(byKey('limit-cost_center')).value, 'سيارة العائلة');
      await fill(tester, 'limit-amount', '2500');
      await tapKey(tester, 'cost-center-limit-save');
      expect(h.api.lastBody(route), {
        'scope_type': 'cost_center',
        'scope_id': 'car',
        'period': 'monthly',
        'amount': money(250000),
        'rollover': false,
        'alert_thresholds': [80, 100],
      });
      expect(find.text(h.s('budgets.cost_centers.added')), findsOneWidget);
      await scrollTo(tester, byKey('cost-center-limit-made0'));
      expect(inside('cost-center-limit-made0', 'سيارة العائلة'), findsOneWidget);
      expect(byKey('project-limit-made0'), findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('it leads to what the car cost in the month', (tester) async {
    final h = withCars(budgets: (h) => [h.projectLimit('limit', 'car', 250000, scope: 'cost_center')]);
    await h.start(tester, openBudgets);
    await tapKey(tester, 'cost-center-limit-limit');
    final query = queryOf(h.api.sent('GET /transactions').last);
    expect(query['filter[cost_center_id]'], 'car');
    expect(query.containsKey('filter[project_id]'), isFalse);
    expect((query['filter[occurred_on][from]'], query['filter[occurred_on][to]']), ('2026-12-01', '2026-12-31'));
  });

  testWidgets('it is changed, a lost answer is looked up, and it is deleted', (tester) async {
    final h = withCars(budgets: (h) => [h.projectLimit('limit', 'car', 250000, scope: 'cost_center')]);
    h.losesAnswer('PATCH /budgets/limit', (request) => h.changeLimit('limit', request));
    h.losesAnswer('DELETE /budgets/limit', (_) => h.deleteLimit('limit'));
    await h.start(tester, openBudgets);
    await tapKey(tester, 'cost-center-limit-open-limit');
    await fill(tester, 'limit-amount', '4000');
    await tapKey(tester, 'cost-center-limit-save');
    expect(h.api.sent('PATCH /budgets/limit'), hasLength(1));
    await scrollTo(tester, byKey('cost-center-limit-limit'));
    expect(inside('cost-center-limit-limit', '4,000'), findsWidgets);
    await waitForMessage(tester);
    await tapKey(tester, 'cost-center-limit-open-limit');
    await tapKey(tester, 'cost-center-limit-delete');
    await tapText(tester, t('budgets.projects.remove'));
    expect(find.text(t('budgets.projects.removed')), findsOneWidget);
    expect(byKey('cost-center-limit-limit'), findsNothing);
  });

  testWidgets('a new one whose answer was lost is not set twice', (tester) async {
    final h = withCars();
    await h.start(tester, openBudgets);
    await tapKey(tester, 'cost-center-limit-add');
    await tapKey(tester, 'limit-cost_center');
    await tapKey(tester, 'pick-asset-flat');
    await fill(tester, 'limit-amount', '900');
    h.losesAnswer(route, h.addLimit);
    await tapKey(tester, 'cost-center-limit-save');
    expect(h.api.sent(route), hasLength(1));
    expect(find.text(t('budgets.cost_centers.added')), findsOneWidget);
  });

  testWidgets('one that is hidden has words, and names that did not come say so', (tester) async {
    final h = withCars(
      budgets: (h) => [
        h.projectLimit('a', 'car', 250000, scope: 'cost_center'),
        h.projectLimit('b', 'flat', 250000, scope: 'cost_center'),
      ],
    );
    h.api
      ..fails('GET /cost-centers/car', 404, 'not_found')
      ..fails('GET /cost-centers/flat', 500, 'server_error');
    await h.start(tester, openBudgets);
    await scrollTo(tester, byKey('cost-center-limit-a'));
    expect(inside('cost-center-limit-a', t('budgets.cost_centers.unnamed')), findsOneWidget);
    await scrollTo(tester, find.text(t('budgets.cost_centers.names_failed')));
  });

  testWidgets('a car that changes changes the plan', (tester) async {
    final h = withCars(budgets: (h) => [h.projectLimit('limit', 'car', 250000, scope: 'cost_center')]);
    await h.start(tester, openBudgets);
    await scrollTo(tester, byKey('cost-center-limit-limit'));
    h.budgets = [];
    h.container.read(costCenterChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('cost-center-limit-limit'), findsNothing);
  });

  testWidgets('without cars there is nothing about them', (tester) async {
    final h = withCars(
      permissions: planRights,
      budgets: (h) => [h.projectLimit('limit', 'car', 250000, scope: 'cost_center')],
    );
    await h.start(tester, openBudgets);
    await scrollTo(tester, byKey('project-limit-add'));
    expect(byKey('cost-center-limits'), findsNothing);
    expect(h.api.sent('GET /cost-centers/car'), isEmpty);
  });

  testWidgets('the home widget names the car', (tester) async {
    final h = withCars();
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
              {...usageJson(100, 50), 'type': 'cost_center', 'id': 'car', 'category': null},
            ],
          },
        },
      ],
    });
    await h.pump(tester, small: true);
    await scrollTo(tester, byKey('home-budget-costCenter-car'));
    expect(inside('home-budget-costCenter-car', 'سيارة العائلة'), findsOneWidget);
  });
}
