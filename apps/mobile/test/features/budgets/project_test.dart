import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/budgets/budgets_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show PickRow;

import 'support.dart';

const route = 'POST /budgets';

Future<BudgetHarness> openPlan(WidgetTester tester, {String language = 'ar', BudgetHarness? harness}) async {
  final h = harness ?? (BudgetHarness(language: language, mode: 'envelope')..budgets = []);
  await h.start(tester, openBudgets);
  return h;
}

Future<void> choose(WidgetTester tester, String project) async {
  await tapKey(tester, 'limit-project');
  await tapText(tester, project);
}

Future<void> openNew(WidgetTester tester, {String amount = '3000'}) async {
  await tapKey(tester, 'project-limit-add');
  await choose(tester, 'متجر النور');
  if (amount.isNotEmpty) await fill(tester, 'limit-amount', amount);
}

/// Limits for projects.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('a limit for every month, with its alerts ($language)', (tester) async {
      final h = await openPlan(tester, language: language);
      await scrollTo(tester, find.text(h.s('budgets.projects.empty')));
      await openNew(tester);
      await tapKey(tester, 'alert-near');
      await tapKey(tester, 'carry-over');
      await tapKey(tester, 'project-limit-save');
      expect(h.api.lastBody(route), {
        'scope_type': 'project',
        'scope_id': 'shop',
        'period': 'monthly',
        'amount': money(300000),
        'rollover': true,
        'alert_thresholds': [100],
      });
      expect(find.text(h.s('budgets.projects.added')), findsOneWidget);
      await scrollTo(tester, byKey('project-limit-made0'));
      expect(inside('project-limit-made0', h.s('budgets.projects.periods.monthly')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('one amount for a number of days, which shows the month they begin in ($language)', (tester) async {
      final h = await openPlan(tester, language: language);
      await tapKey(tester, 'month-after');
      await tapKey(tester, 'month-after');
      await openNew(tester);
      await tapKey(tester, 'limit-total');
      expect(byKey('carry-over'), findsNothing, reason: 'there is no next month for it');
      await tapKey(tester, 'project-limit-save');
      expect(find.text(h.s('budgets.projects.pick_day')), findsWidgets);
      await tapKey(tester, 'limit-from');
      await chooseDay(tester, '20');
      await tapKey(tester, 'limit-to');
      await chooseDay(tester, '10');
      await tapKey(tester, 'project-limit-save');
      expect(find.text(h.s('budgets.projects.days_order')), findsOneWidget);
      expect(h.api.sent(route), isEmpty);
      await tapKey(tester, 'limit-to');
      await chooseDay(tester, '28');
      await tapKey(tester, 'project-limit-save');
      final body = h.api.lastBody(route);
      expect((body['period'], body['starts_on'], body['ends_on']), ('total', '2026-12-20', '2026-12-28'));
      expect(body['rollover'], isFalse);
      // The screen was in February.
      expect(byKey('month-now'), findsNothing);
      await scrollTo(tester, byKey('project-limit-made0'));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('it needs a project and an amount above zero', (tester) async {
    final h = await openPlan(tester);
    await tapKey(tester, 'project-limit-add');
    await tapKey(tester, 'project-limit-save');
    expect(find.text(t('budgets.projects.missing')), findsOneWidget);
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'limit-amount', '0');
    await tapKey(tester, 'project-limit-save');
    expect(find.text(t('transactions.error.amount')), findsOneWidget);
    expect(h.api.sent(route), isEmpty);
  });

  testWidgets('a lost answer is looked up, and the limit is not set twice', (tester) async {
    final h = await openPlan(tester);
    await openNew(tester);
    h.losesAnswer(route, h.addLimit);
    await tapKey(tester, 'project-limit-save');
    expect(h.api.sent(route), hasLength(1));
    expect(find.text(t('budgets.projects.added')), findsOneWidget);
    expect(h.budgets, hasLength(1));
  });

  testWidgets('when it did not get there, it says so, and another try sets it', (tester) async {
    final h = await openPlan(tester);
    await openNew(tester);
    h.api.on(route, (_) => throw http.ClientException('gone'));
    await tapKey(tester, 'project-limit-save');
    expect(inside('unsure', t('budgets.projects.unsure_new')), findsOneWidget);
    h.api.on(route, h.addLimit);
    await tapKey(tester, 'project-limit-save');
    expect(h.budgets, hasLength(1));
    expect(byKey('project-limit-save'), findsNothing);
  });

  testWidgets('a project that has one already is refused in words', (tester) async {
    final h = await openPlan(tester);
    await openNew(tester);
    h.budgets = [h.projectLimit('web', 'shop', 1)];
    await tapKey(tester, 'project-limit-save');
    expect(inside('form-error', t('budgets.error.exists')), findsOneWidget);
    expect(tester.widget<PickRow>(byKey('limit-project')).value, 'متجر النور');
  });

  testWidgets('a change sends only what changes, and leaves what another client set', (tester) async {
    final h = BudgetHarness(mode: 'envelope');
    h.budgets = [
      h.projectLimit('web', 'shop', 300000, thresholds: [50, 80]),
    ];
    await openPlan(tester, harness: h);
    await tapKey(tester, 'project-limit-open-web');
    await tapKey(tester, 'project-limit-save');
    expect(h.api.sent('PATCH /budgets/web'), isEmpty, reason: 'nothing changed');
    await tapKey(tester, 'project-limit-open-web');
    await tapKey(tester, 'alert-near');
    await tapKey(tester, 'project-limit-save');
    expect(h.api.lastBody('PATCH /budgets/web'), {
      'alert_thresholds': [50],
    });
    await waitForMessage(tester);
    await tapKey(tester, 'project-limit-open-web');
    await fill(tester, 'limit-amount', '4000');
    await tapKey(tester, 'project-limit-save');
    expect(h.api.lastBody('PATCH /budgets/web'), {'amount': money(400000)});
    await scrollTo(tester, byKey('project-limit-web'));
    expect(inside('project-limit-web', '4,000'), findsOneWidget);
  });

  testWidgets('a change whose answer was lost is looked up', (tester) async {
    final h = BudgetHarness(mode: 'envelope');
    await openPlan(tester, harness: h);
    await tapKey(tester, 'project-limit-open-web');
    h.losesAnswer('PATCH /budgets/web', (request) => h.changeLimit('web', request));
    await fill(tester, 'limit-amount', '4000');
    await tapKey(tester, 'project-limit-save');
    expect(h.api.sent('PATCH /budgets/web'), hasLength(1));
    expect(byKey('project-limit-save'), findsNothing);
    await waitForMessage(tester);

    await tapKey(tester, 'project-limit-open-web');
    h.api.on('PATCH /budgets/web', (_) => throw http.ClientException('gone'));
    await fill(tester, 'limit-amount', '5000');
    await tapKey(tester, 'project-limit-save');
    expect(inside('unsure', t('budgets.unsure')), findsOneWidget);
    expect(fieldValue(tester, 'limit-amount').text, '5000');
  });

  testWidgets('deleting asks first, and a lost answer is looked up', (tester) async {
    final h = BudgetHarness(mode: 'envelope');
    await openPlan(tester, harness: h);
    await tapKey(tester, 'project-limit-open-web');
    await tapKey(tester, 'project-limit-delete');
    await tapText(tester, t('common.cancel'));
    expect(h.api.sent('DELETE /budgets/web'), isEmpty);
    h.losesAnswer('DELETE /budgets/web', (_) => h.deleteLimit('web'));
    await tapKey(tester, 'project-limit-delete');
    await tapText(tester, t('budgets.projects.remove'));
    expect(find.text(t('budgets.projects.removed')), findsOneWidget);
    await scrollTo(tester, byKey('project-limit-chat'));
    expect(byKey('project-limit-web'), findsNothing);
  });

  testWidgets('what the answer allows is what is offered', (tester) async {
    final h = BudgetHarness(mode: 'envelope');
    h.budgets = [
      {
        ...h.projectLimit('web', 'shop', 300000),
        'can': {'update': false, 'delete': true},
      },
    ];
    await openPlan(tester, harness: h);
    await tapKey(tester, 'project-limit-open-web');
    expect(byKey('project-limit-save'), findsNothing);
    expect(byKey('limit-amount'), findsNothing);
    expect(byKey('project-limit-delete'), findsOneWidget);
  });

  testWidgets('what is typed is not lost without a question, and a hidden amount stays hidden', (tester) async {
    final h = BudgetHarness(mode: 'envelope')..hideBalances();
    await openPlan(tester, harness: h);
    await tapKey(tester, 'project-limit-open-web');
    expect(byKey('limit-amount'), findsNothing);
    await tapKey(tester, 'limit-amount-hidden');
    await fill(tester, 'limit-amount', '7');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
  });

  testWidgets('a lost answer is found in the month of the workspace', (tester) async {
    final h = BudgetHarness(mode: 'envelope')..budgets = [];
    h.api.on(
      'GET /budgets/status',
      (request) => FakeApi.jsonResponse({'data': h.status(queryOf(request)['month'] ?? '2027-01')}),
    );
    await openPlan(tester, harness: h);
    await openNew(tester);
    h.losesAnswer(route, (request) {
      final answer = h.addLimit(request);
      h.budgets = [h.projectLimit('made0', 'shop', 300000, from: '2027-01-01')];
      return answer;
    });
    await tapKey(tester, 'project-limit-save');
    expect(find.text(t('budgets.projects.added')), findsOneWidget);
  });

  testWidgets('what is missing is said until it is there', (tester) async {
    await openPlan(tester);
    await tapKey(tester, 'project-limit-add');
    await tapKey(tester, 'project-limit-save');
    await choose(tester, 'متجر النور');
    expect(find.text(t('budgets.projects.missing')), findsNothing);
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'limit-amount', '5');
    expect(find.text(t('validation.required')), findsNothing);
  });
}
