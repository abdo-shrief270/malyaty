import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/goals/goals_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// The page of one goal.
void main() {
  Future<GoalHarness> open(
    WidgetTester tester, {
    String id = 'aswan',
    String language = 'ar',
    List<String> permissions = savingRights,
    void Function(GoalHarness h)? prepare,
  }) async {
    final h = GoalHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, (context) => openGoal(context, id));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('what is saved, what it takes and what was put in ($language)', (tester) async {
      final h = await open(tester, language: language);
      expect(inside('goal-saved', '15,000'), findsOneWidget);
      expect(inside('goal-saved', '24,000'), findsOneWidget);
      expect(inside('goal-saved', '2027'), findsOneWidget, reason: 'by when');
      expect(inside('goal-tiles', '9,000'), findsOneWidget);
      expect(inside('goal-tiles', '1,500'), findsOneWidget);
      await scrollTo(tester, byKey('contribution-p2'));
      expect(inside('contribution-p1', h.s('month.12')), findsWidgets);
      expect(inside('contribution-p2', '2025'), findsWidgets, reason: 'another year is said');
      await scrollTo(tester, byKey('contribution-p4'));
      expect(inside('contribution-p3', 'عيدية'), findsOneWidget);
      expect(inside('contribution-p4', h.s('goals.put_in.not_counted')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a goal that is reached says so, and still takes money', (tester) async {
    await open(tester, id: 'hard');
    expect(inside('goal-saved', t('goals.reached')), findsOneWidget);
    expect(inside('goal-tiles', t('goals.missing')), findsNothing);
    expect(byKey('goal-put'), findsOneWidget);
    await scrollTo(tester, byKey('goal-contributions'));
    expect(find.text(t('goals.put_in.empty')), findsOneWidget);
  });

  testWidgets('a viewer sees it and changes nothing', (tester) async {
    await open(tester, permissions: savingViewerRights);
    expect(byKey('goal-put'), findsNothing);
    await scrollTo(tester, byKey('contribution-p1'));
    await tapKey(tester, 'contribution-p1');
    expect(byKey('contribution-take-back'), findsNothing);
    await tapKey(tester, 'contribution-p3');
    expect(byKey('contribution-transaction'), findsOneWidget);
    expect(byKey('contribution-take-back'), findsNothing);
    await tapKey(tester, 'contribution-transaction');
    expect(find.text('راتب ديسمبر'), findsWidgets);
    await goBack(tester);
    for (final button in ['goal-edit', 'goal-archive', 'goal-delete']) {
      expect(byKey(button), findsNothing);
    }
  });

  testWidgets('without the transactions and the accounts nothing leads there', (tester) async {
    await open(tester, permissions: goalRights);
    expect(inside('goal-tiles', 'حساب الراتب'), findsOneWidget);
    await tapKey(tester, 'goal-account');
    expect(byKey('goal-tiles'), findsOneWidget);
    await tapKey(tester, 'contribution-p3');
    expect(byKey('contribution-transaction'), findsNothing);
    expect(byKey('contribution-take-back'), findsOneWidget);
  });

  testWidgets('what was put in is taken back after a question, and the goal follows', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'contribution-p3');
    await tapKey(tester, 'contribution-take-back');
    expect(find.textContaining('تبقى المعاملة كما هي'), findsOneWidget);
    await tapText(tester, t('common.cancel'));
    expect(h.api.sent('DELETE /goals/aswan/contributions/p3'), isEmpty);
    await tapKey(tester, 'contribution-p3');
    await tapKey(tester, 'contribution-take-back');
    await tapText(tester, t('goals.put_in.take_back'));
    expect(h.api.sent('DELETE /goals/aswan/contributions/p3'), hasLength(1));
    expect(byKey('contribution-p3'), findsNothing);
    expect(find.text(t('goals.put_in.taken_back')), findsOneWidget);
    await tester.scrollUntilVisible(byKey('goal-saved'), -200, scrollable: find.byType(Scrollable).last);
    expect(inside('goal-saved', '11,500'), findsOneWidget);
  });

  testWidgets('an answer that is lost while taking back says so, and the list is asked again', (tester) async {
    final h = await open(tester);
    h.api.on('DELETE /goals/aswan/contributions/p1', (_) {
      h.putIn['aswan'] = [...h.putIn['aswan']!.skip(1)];
      return FakeApi.error(502, 'server_error', 'No.');
    });
    await tapKey(tester, 'contribution-p1');
    await tapKey(tester, 'contribution-take-back');
    await tapText(tester, t('goals.put_in.take_back'));
    expect(find.text(t('projects.unsure.act')), findsOneWidget);
    expect(byKey('contribution-p1'), findsNothing);
  });

  testWidgets('archived after a question, and brought back', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'goal-archive');
    await tapText(tester, t('goals.archive.action'));
    expect(h.api.lastBody('PATCH /goals/aswan'), {'is_archived': true});
    expect(byKey('goal-tiles'), findsNothing, reason: 'back where it was opened');
    expect(find.text(t('goals.archive.done')), findsOneWidget);
    await waitForMessage(tester);
    await tester.pumpWidget(const SizedBox());

    final again = await open(tester, id: 'bike');
    expect(byKey('goal-put'), findsNothing);
    expect(byKey('goal-archive'), findsNothing);
    await tapText(tester, t('goals.archive.restore'));
    expect(again.api.lastBody('PATCH /goals/bike'), {'is_archived': false});
    expect(byKey('goal-archived'), findsNothing);
    expect(byKey('goal-put'), findsOneWidget);
  });

  testWidgets('a refusal stands at the button, and nothing closes', (tester) async {
    final h = await open(tester);
    h.api.fails('PATCH /goals/aswan', 403, 'forbidden', message: 'You may not.');
    await tapKey(tester, 'goal-archive');
    await tapText(tester, t('goals.archive.action'));
    expect(byKey('form-error'), findsOneWidget);
    expect(byKey('goal-archive'), findsOneWidget);
  });

  testWidgets('deleted after a question; that it was gone already is fine', (tester) async {
    final h = await open(tester);
    h.api.fails('DELETE /goals/aswan', 404, 'not_found');
    await tapKey(tester, 'goal-delete');
    expect(find.text(t('goals.remove.text')), findsOneWidget);
    await tapText(tester, t('goals.remove.action'));
    expect(byKey('goal-tiles'), findsNothing);
    expect(find.text(t('goals.remove.done')), findsOneWidget);
  });

  testWidgets('deleted from another page of it: the page underneath says so', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'goal-put');
    await fill(tester, 'contribution-amount 0', '100');
    h.api.fails('POST /goals/aswan/contributions', 500, 'server_error');
    await tapKey(tester, 'contribution-save');
    await tapKey(tester, 'unsure-look');
    await tapKey(tester, 'goal-delete');
    await tapText(tester, t('goals.remove.action'));
    expect(find.text(t('goals.remove.done')), findsOneWidget);
    await goBack(tester);
    await tapText(tester, t('leave.unsaved'));
    expect(find.text(t('goals.gone')), findsOneWidget);
    expect(byKey('goal-delete'), findsNothing);
  });

  testWidgets('a goal somebody else deleted says so', (tester) async {
    final h = await open(tester);
    h.goals = [];
    h.container.read(goalChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('goals.gone')), findsOneWidget);
    expect(byKey('goal-put'), findsNothing);
  });

  testWidgets('without a connection it stays as it was, and a failure at the start can be tried again', (tester) async {
    final h = await open(tester);
    h.api.offline = true;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(inside('goal-saved', '15,000'), findsOneWidget);
    expect(find.text(t('home.offline')), findsOneWidget);
    await tester.pumpWidget(const SizedBox());

    final fresh = await open(tester, prepare: (h) => h.api.fails('GET /goals/aswan', 500, 'server_error'));
    expect(byKey('goal-saved'), findsNothing);
    fresh.knowsGoal('aswan');
    await tapText(tester, t('common.try_again'));
    expect(byKey('goal-saved'), findsOneWidget);
  });

  testWidgets('the page closes with its workspace, and a late answer says nothing in the next one', (tester) async {
    final h = await open(tester);
    final late = Completer<http.Response>();
    h.api.on('PATCH /goals/aswan', (_) => late.future);
    await tapKey(tester, 'goal-archive');
    await tester.tap(find.text(t('goals.archive.action')).last);
    await tester.pump(const Duration(milliseconds: 300));
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    late.complete(FakeApi.jsonResponse({'data': h.goalOf('aswan')}));
    await tester.pumpAndSettle();
    expect(find.textContaining('رحلة أسوان'), findsNothing);
    expect(find.text(t('goals.archive.done')), findsNothing);
  });
}
