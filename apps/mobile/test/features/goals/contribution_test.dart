import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/privacy/balance_visibility.dart';
import 'package:malyaty/features/goals/domain/goal.dart';
import 'package:malyaty/features/goals/goals_feature.dart' show openGoal;
import 'package:malyaty/features/goals/presentation/contribution_form_screen.dart';
import 'package:malyaty/features/goals/presentation/goals_providers.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const route = 'POST /goals/aswan/contributions';

/// The note that money was put aside.
void main() {
  Future<GoalHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    List<String> permissions = savingRights,
    void Function(GoalHarness h)? prepare,
  }) async {
    final h = GoalHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, (context) => putAside(context, goal: Goal.fromJson(h.goalOf('aswan')!)));
    return h;
  }

  /// Without a goal, as the quick action of the home page does.
  Future<GoalHarness> openAny(WidgetTester tester, {void Function(GoalHarness h)? prepare}) async {
    final h = GoalHarness();
    prepare?.call(h);
    await h.pump(tester, small: true);
    await tapText(tester, t('goals.put_aside'));
    return h;
  }

  Future<void> typeAmount(WidgetTester tester, String amount) => fill(tester, 'contribution-amount 0', amount);

  for (final language in ['ar', 'en']) {
    testWidgets('an amount, a day and a note, and the page of the goal follows ($language)', (tester) async {
      final h = GoalHarness(language: language);
      await h.start(tester, (context) => openGoal(context, 'aswan'));
      await tapKey(tester, 'goal-put');
      expect(find.textContaining('1,500'), findsWidgets, reason: 'what each month takes');
      await typeAmount(tester, '1500');
      await fill(tester, 'contribution-note', 'عيدية');
      await tapKey(tester, 'contribution-day');
      await chooseDay(tester, '20');
      await tapKey(tester, 'contribution-save');
      expect(h.api.lastBody(route), {'amount': money(150000), 'contributed_on': '2026-12-20', 'note': 'عيدية'});
      expect(inside('goal-saved', '16,500'), findsOneWidget);
      await scrollTo(tester, byKey('contribution-put1'));
      expect(inside('contribution-put1', '1,500'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the last of it says that the goal is reached', (tester) async {
    await open(tester);
    await typeAmount(tester, '9000');
    await tapKey(tester, 'contribution-save');
    expect(find.textContaining('وصلت إلى هدفك'), findsOneWidget);
  });

  testWidgets('a day is sent only when one was chosen: the API knows which day it is in the workspace', (tester) async {
    final h = await open(tester);
    await typeAmount(tester, '100');
    await tapKey(tester, 'contribution-save');
    expect(h.api.lastBody(route), {'amount': money(10000)});
  });

  testWidgets('another goal in another currency reads the typed digits again', (tester) async {
    final h = await openAny(
      tester,
      prepare: (h) => h.goals = [...h.goals, goalJson('tokyo', 'طوكيو', target: 500000, saved: 0, currency: 'JPY')],
    );
    h.knowsGoal('tokyo');
    await tapKey(tester, 'contribution-goal');
    await tapKey(tester, 'pick-goal-aswan');
    await typeAmount(tester, '100');
    await tapKey(tester, 'contribution-goal');
    await tapKey(tester, 'pick-goal-tokyo');
    expect(fieldValue(tester, 'contribution-amount 0').text, '100');
    await tapKey(tester, 'contribution-save');
    expect(h.api.lastBody('POST /goals/tokyo/contributions'), {'amount': money(100, 'JPY')});
  });

  testWidgets('a hidden amount of a transaction does not go to a goal in another currency', (tester) async {
    final h = await openAny(
      tester,
      prepare: (h) {
        h.goals = [...h.goals, goalJson('tokyo', 'طوكيو', target: 500000, saved: 0, currency: 'JPY')];
        h.entries = [
          entryJson('move', amount: 20000, day: '2026-12-10', description: 'إلى حساب الادخار'),
          ...h.entries,
        ];
      },
    );
    h
      ..knowsGoal('tokyo')
      ..knows('move');
    h.container.read(balanceHiddenProvider.notifier).toggle();
    await tapKey(tester, 'contribution-goal');
    await tapKey(tester, 'pick-goal-aswan');
    await tapKey(tester, 'contribution-transaction-row');
    await tapKey(tester, 'moved-move');
    expect(byKey('contribution-amount-hidden'), findsOneWidget);
    await tapKey(tester, 'contribution-goal');
    await tapKey(tester, 'pick-goal-tokyo');
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('validation.required')), findsOneWidget);
    expect(h.api.sent('POST /goals/tokyo/contributions'), isEmpty);
  });

  testWidgets('offline, the list the phone kept does not say that there is no goal', (tester) async {
    final h = GoalHarness();
    await h.pump(tester, small: true);
    await h.container.read(goalFeedLoaderProvider(GoalShow.current).future);
    await tester.pumpAndSettle();
    void goes(String route) => h.api.on(route, (_) => throw http.ClientException('offline'));
    goes('GET /goals');
    await tapText(tester, t('goals.put_aside'));
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(find.text(t('goals.put.none_left')), findsNothing);
    expect(find.text(t('goals.empty')), findsNothing);
    h.api.on('GET /goals', (request) => FakeApi.jsonResponse(h.goalPage(request)));
    await tapText(tester, t('common.try_again'));
    expect(byKey('contribution-save'), findsOneWidget);
  });

  testWidgets('what is put right is red no more, and the rest stays', (tester) async {
    await openAny(tester);
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('goals.put.missing_goal')), findsOneWidget);
    expect(find.text(t('validation.required')), findsOneWidget);
    await typeAmount(tester, '100');
    expect(find.text(t('validation.required')), findsNothing);
    expect(find.text(t('goals.put.missing_goal')), findsOneWidget);
    await tapKey(tester, 'contribution-goal');
    await tapKey(tester, 'pick-goal-aswan');
    expect(find.text(t('goals.put.missing_goal')), findsNothing);
    expect(byKey('form-error'), findsNothing);
  });

  for (final (status, code) in [(422, 'validation_failed'), (403, 'forbidden'), (429, 'rate_limited')]) {
    testWidgets('a lost answer is still said after $status: the first try may be there', (tester) async {
      final h = await open(tester);
      await typeAmount(tester, '100');
      h.api.fails(route, 502, 'server_error');
      await tapKey(tester, 'contribution-save');
      expect(find.text(t('goals.put.unsure.lost')), findsOneWidget);
      h.api.fails(route, status, code);
      await typeAmount(tester, '200');
      await tapKey(tester, 'contribution-save');
      expect(find.text(t('goals.put.unsure.lost')), findsOneWidget);
      expect(byKey('form-error'), findsNWidgets(2), reason: 'and why this one was refused');
    });
  }

  testWidgets('no amount, no note', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('validation.required')), findsOneWidget);
    await typeAmount(tester, '0');
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('transactions.error.amount')), findsOneWidget);
    expect(h.api.sent(route), isEmpty);
  });

  testWidgets('a lost answer: saving again as it is notes it once', (tester) async {
    final h = await open(tester);
    await typeAmount(tester, '100');
    h.api.on(route, (request) {
      h.contribute('aswan', request);
      return FakeApi.error(502, 'server_error', 'No.');
    });
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('goals.put.unsure.lost')), findsOneWidget);
    h.api.fails(route, 409, 'idempotency_in_progress');
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('goals.put.unsure.running')), findsOneWidget);
    h.knowsGoal('aswan');
    await tapKey(tester, 'contribution-save');
    expect(h.addedOnce, 1);
    expect(h.keysOf(route).toSet(), hasLength(1));
    expect(find.text(t('goals.put.text')), findsNothing);
  });

  testWidgets('after an answer that stays a failure it is noted anew only on purpose', (tester) async {
    final h = await open(tester);
    await typeAmount(tester, '100');
    h.api.fails(route, 500, 'server_error');
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('goals.put.unsure.stuck')), findsOneWidget);
    await tapKey(tester, 'unsure-look');
    expect(byKey('goal-saved'), findsOneWidget);
    await goBack(tester);
    h.knowsGoal('aswan');
    await tapKey(tester, 'unsure-again');
    expect(h.keysOf(route).toSet(), hasLength(2));
    expect(h.addedOnce, 1);
  });

  testWidgets('a goal that was archived meanwhile says so, and what is typed stays', (tester) async {
    final h = await open(tester);
    await typeAmount(tester, '100');
    h.api.fails(route, 409, 'goal_is_archived');
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('goals.error.is_archived')), findsOneWidget);
    expect(fieldValue(tester, 'contribution-amount 0').text, '100');
  });

  testWidgets('a transaction fills what is empty, and the amount is never more than it', (tester) async {
    final h = await open(
      tester,
      prepare: (h) => h.entries = [
        entryJson('move', amount: 20000, day: '2026-12-10', description: 'إلى حساب الادخار'),
        ...h.entries,
      ],
    );
    h.knows('move');
    await tapKey(tester, 'contribution-transaction-row');
    final asked = h.api.sent('GET /transactions').last.url.queryParameters;
    expect(asked['filter[status]'], 'posted');
    expect(asked['filter[visibility]'], 'workspace');
    expect(asked['filter[amount][currency]'], 'EGP');
    await type(tester, 'moved-search', 'الادخار');
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    expect(h.api.sent('GET /transactions').last.url.queryParameters['filter[search]'], 'الادخار');
    await tapKey(tester, 'moved-move');
    expect(fieldValue(tester, 'contribution-amount 1').text, '200');
    await fill(tester, 'contribution-amount 1', '201');
    await tapKey(tester, 'contribution-save');
    expect(find.textContaining('أكثر من مبلغ المعاملة'), findsOneWidget);
    await fill(tester, 'contribution-amount 1', '150');
    await tapKey(tester, 'contribution-save');
    expect(h.api.lastBody(route), {'amount': money(15000), 'contributed_on': '2026-12-10', 'transaction_id': 'move'});
  });

  testWidgets('a search without a match says so, and no transaction is offered without the right to see them', (
    tester,
  ) async {
    await open(tester);
    await tapKey(tester, 'contribution-transaction-row');
    await type(tester, 'moved-search', 'xyz');
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    expect(find.textContaining('لا توجد معاملة تطابق'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());

    await open(tester, permissions: goalRights);
    expect(byKey('contribution-transaction-row'), findsNothing);
  });

  testWidgets('the quick action asks for which goal, of those that still take money', (tester) async {
    final h = await openAny(tester);
    await typeAmount(tester, '100');
    await tapKey(tester, 'contribution-save');
    expect(find.text(t('goals.put.missing_goal')), findsOneWidget);
    await tapKey(tester, 'contribution-goal');
    expect(byKey('pick-goal-hard'), findsNothing, reason: 'reached');
    await tapKey(tester, 'pick-goal-aswan');
    await tapKey(tester, 'contribution-save');
    expect(h.api.lastBody(route)['amount'], money(10000));
  });

  testWidgets('with one goal the quick action is about it', (tester) async {
    final h = await openAny(tester, prepare: (h) => h.goals = [...h.goals.where((goal) => goal['id'] == 'aswan')]);
    expect(inside('contribution-goal', 'رحلة أسوان'), findsOneWidget);
    await typeAmount(tester, '100');
    await tapKey(tester, 'contribution-save');
    expect(h.addedOnce, 1);
  });

  testWidgets('without a goal the quick action leads to the first one, and then opens the form', (tester) async {
    await openAny(tester, prepare: (h) => h.goals = []);
    expect(find.text(t('goals.empty')), findsOneWidget);
    await tapText(tester, t('goals.add'));
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '100');
    await tapKey(tester, 'goal-save');
    expect(inside('contribution-goal', 'كاميرا'), findsOneWidget);
  });

  testWidgets('where every goal is reached, the quick action says so', (tester) async {
    await openAny(tester, prepare: (h) => h.goals = [...h.goals.where((goal) => goal['id'] == 'hard')]);
    expect(find.text(t('goals.put.none_left')), findsOneWidget);
  });

  testWidgets('what was typed is not lost without a question', (tester) async {
    await open(tester);
    await typeAmount(tester, '100');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    expect(fieldValue(tester, 'contribution-amount 0').text, '100');
  });

  testWidgets('left while it is on its way, the person is told where to look', (tester) async {
    final h = await open(tester);
    final late = Completer<http.Response>();
    h.api.on(route, (_) => late.future);
    await typeAmount(tester, '100');
    await tester.tap(byKey('contribution-save'));
    await tester.pump();
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    await tester.tap(find.text(t('leave.go')).last);
    await tester.pump(const Duration(seconds: 1));
    late.complete(FakeApi.error(504, 'server_error', 'No.'));
    await tester.pumpAndSettle();
    expect(find.text(t('goals.unsure.put_left')), findsOneWidget);
  });
}
