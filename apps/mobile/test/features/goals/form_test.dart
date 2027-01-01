import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/goals/domain/goal.dart';
import 'package:malyaty/features/goals/presentation/goal_form_screen.dart';
import 'package:material_ui/material_ui.dart' show BackButton, SizedBox;

import 'support.dart';

const route = 'POST /goals';

/// The form of a goal.
void main() {
  Future<GoalHarness> openNew(WidgetTester tester, {String language = 'ar'}) async {
    final h = GoalHarness(language: language);
    await h.start(tester, addGoal);
    return h;
  }

  Future<GoalHarness> change(WidgetTester tester, String id, {void Function(GoalHarness h)? prepare}) async {
    final h = GoalHarness();
    prepare?.call(h);
    await h.start(tester, (context) => changeGoal(context, Goal.fromJson(h.goalOf(id)!)));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('a new goal: name, amount, day and where it is kept ($language)', (tester) async {
      final h = await openNew(tester, language: language);
      await fill(tester, 'goal-name', 'كاميرا');
      await fill(tester, 'goal-amount', '12500');
      await tapKey(tester, 'goal-day');
      await chooseDay(tester, '31');
      await tapKey(tester, 'goal-account-row');
      await tapText(tester, 'حساب الراتب');
      await tapKey(tester, 'goal-save');
      expect(h.api.lastBody(route), {
        'name': 'كاميرا',
        'target': money(1250000),
        'target_on': '2026-12-31',
        'account_id': 'salary',
      });
      expect(h.keysOf(route).single, isNotNull);
      expect(byKey('goal-name'), findsNothing);
      expect(find.text(h.s('goals.added')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('what is missing is said at its field, and nothing is sent', (tester) async {
    final h = await openNew(tester);
    await tapKey(tester, 'goal-save');
    expect(find.text(t('goals.form.missing_name')), findsOneWidget);
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '0');
    await tapKey(tester, 'goal-save');
    expect(find.text(t('transactions.error.amount')), findsOneWidget);
    expect(h.api.sent(route), isEmpty);
  });

  testWidgets('a private account is not offered to a goal everybody sees', (tester) async {
    final h = await openNew(tester);
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '100');
    await tapKey(tester, 'goal-account-row');
    await tapText(tester, 'محفظة الهاتف');
    expect(find.text(t('goals.form.private_account')), findsOneWidget);
    await tapKey(tester, 'goal-save');
    expect(h.api.sent(route), isEmpty);
    await tapVisible(tester, find.byTooltip(t('goals.form.clear_account')));
    await tapKey(tester, 'goal-save');
    expect(h.api.lastBody(route).containsKey('account_id'), isFalse);
  });

  testWidgets('a lost answer: saving again as it is adds one goal, not two', (tester) async {
    final h = await openNew(tester);
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '100');
    final answer = h.api;
    final before = h.goals.length;
    // It was added, and the answer was lost.
    answer.on(route, (request) {
      h.create(request);
      return FakeApi.error(504, 'server_error', 'No.');
    });
    await tapKey(tester, 'goal-save');
    expect(find.text(t('goals.form.unsure.lost')), findsOneWidget);
    await tapKey(tester, 'unsure-look');
    expect(byKey('goals-add'), findsOneWidget);
    await goBack(tester);
    answer.on(route, h.create);
    await tapKey(tester, 'goal-save');
    expect(h.goals, hasLength(before + 1));
    expect(h.keysOf(route).toSet(), hasLength(1));
  });

  testWidgets('a lost answer is still said after a refusal, and what is put right is red no more', (tester) async {
    final h = GoalHarness();
    await h.start(tester, addGoal);
    await tapKey(tester, 'goal-save');
    expect(find.text(t('goals.form.missing_name')), findsOneWidget);
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'goal-name', 'كاميرا');
    expect(find.text(t('goals.form.missing_name')), findsNothing);
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'goal-amount', '100');
    expect(byKey('form-error'), findsNothing);
    h.api.fails('POST /goals', 502, 'server_error');
    await tapKey(tester, 'goal-save');
    expect(find.text(t('goals.form.unsure.lost')), findsOneWidget);
    h.api.fails('POST /goals', 429, 'rate_limited');
    await tapKey(tester, 'goal-save');
    expect(find.text(t('goals.form.unsure.lost')), findsOneWidget);
    expect(byKey('form-error'), findsNWidgets(2), reason: 'and why this one was refused');
  });

  testWidgets('a request that is stuck is sent as a new one only on purpose', (tester) async {
    final h = await openNew(tester);
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '100');
    h.api.fails(route, 500, 'server_error');
    await tapKey(tester, 'goal-save');
    expect(find.text(t('goals.form.unsure.stuck')), findsOneWidget);
    h.api.on(route, h.create);
    await tapKey(tester, 'unsure-again');
    expect(h.keysOf(route).toSet(), hasLength(2));
    expect(byKey('goal-name'), findsNothing);
  });

  testWidgets('only what changed is sent, and nothing when nothing did', (tester) async {
    final h = await change(tester, 'laptop');
    await tapKey(tester, 'goal-save');
    expect(h.api.sent('PATCH /goals/laptop'), isEmpty);
    await tester.pumpWidget(const SizedBox());

    final again = await change(tester, 'laptop');
    await fill(tester, 'goal-name', 'لابتوب للعمل');
    await tapVisible(tester, find.byTooltip(t('goals.form.clear_day')));
    await tapKey(tester, 'goal-save');
    // The account is not named: it may only be hidden from this member.
    expect(again.api.lastBody('PATCH /goals/laptop'), {'name': 'لابتوب للعمل', 'target_on': null});
  });

  testWidgets('the currency stays once money was put in, and can change before that', (tester) async {
    await change(tester, 'laptop');
    expect(find.text(t('goals.form.currency_stays')), findsOneWidget);
    expect(find.byTooltip(t('amount.change_currency')), findsNothing);
    await tester.pumpWidget(const SizedBox());

    final h = await change(
      tester,
      'laptop',
      prepare: (h) => h.changeGoal('laptop', goalJson('laptop', 'لابتوب', saved: 0)),
    );
    expect(find.text(t('goals.form.currency_stays')), findsNothing);
    // Somebody put money in meanwhile.
    h.api.fails('PATCH /goals/laptop', 409, 'goal_has_contributions');
    await fill(tester, 'goal-amount', '50');
    await tapKey(tester, 'goal-save');
    expect(find.text(t('goals.error.has_contributions')), findsOneWidget);
  });

  testWidgets('a day that has passed stays when it is not touched', (tester) async {
    final h = await change(
      tester,
      'laptop',
      prepare: (h) => h.changeGoal('laptop', goalJson('laptop', 'لابتوب', day: '2026-11-01')),
    );
    await fill(tester, 'goal-name', 'لابتوب للعمل');
    await tapKey(tester, 'goal-save');
    expect(h.api.lastBody('PATCH /goals/laptop'), {'name': 'لابتوب للعمل'});
  });

  testWidgets('a lost answer to a change can be sent again', (tester) async {
    final h = await change(tester, 'laptop');
    h.api.fails('PATCH /goals/laptop', 502, 'server_error');
    await fill(tester, 'goal-name', 'لابتوب للعمل');
    await tapKey(tester, 'goal-save');
    expect(find.text(t('projects.unsure.change')), findsOneWidget);
    expect(fieldValue(tester, 'goal-name').text, 'لابتوب للعمل');
    h.knowsGoal('laptop');
    await tapKey(tester, 'goal-save');
    expect(byKey('goal-name'), findsNothing);
  });

  testWidgets('a message of the API stands at its field', (tester) async {
    final h = await openNew(tester);
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '100');
    h.api.fails(
      route,
      422,
      'validation_failed',
      details: {
        'fields': {
          'account_id': ['This account is archived.'],
        },
      },
    );
    await tapKey(tester, 'goal-save');
    expect(inside('goal-account-row', 'This account is archived.'), findsOneWidget);
  });

  testWidgets('what was typed is not lost without a question', (tester) async {
    await openNew(tester);
    await fill(tester, 'goal-name', 'كاميرا');
    await goBack(tester);
    expect(byKey('goal-name'), findsOneWidget);
    await tapText(tester, t('leave.unsaved'));
    expect(byKey('goal-name'), findsNothing);
  });

  testWidgets('left while it is on its way, the person is told what may be there', (tester) async {
    final h = await openNew(tester);
    final late = Completer<http.Response>();
    h.api.on(route, (_) => late.future);
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '100');
    await tester.tap(byKey('goal-save'));
    await tester.pump();
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    await tester.tap(find.text(t('leave.go')).last);
    await tester.pump(const Duration(seconds: 1));
    late.complete(FakeApi.error(504, 'server_error', 'No.'));
    await tester.pumpAndSettle();
    expect(find.text(t('goals.unsure.new_left')), findsOneWidget);
  });

  testWidgets('hidden amounts stay hidden until somebody wants to change one', (tester) async {
    final h = GoalHarness()..hideBalances();
    await h.start(tester, (context) => changeGoal(context, Goal.fromJson(h.goalOf('laptop')!)));
    expect(find.textContaining('40,000', findRichText: true), findsNothing);
    await tapKey(tester, 'goal-amount-hidden');
    expect(byKey('goal-amount'), findsOneWidget);
  });
}
