import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/budgets/budgets_feature.dart';
import 'package:material_ui/material_ui.dart' show SizedBox;

import 'support.dart';

const route = 'PUT /envelopes';

/// Opens the plan and, from it, the form for the envelope of food: 6,000 are in it, and 14,000 are still to share out.
Future<BudgetHarness> openForm(WidgetTester tester, {String language = 'ar', BudgetHarness? harness}) async {
  final h = harness ?? BudgetHarness(language: language, mode: 'envelope');
  await h.start(tester, openBudgets);
  await tapKey(tester, 'envelope-add-food');
  return h;
}

Future<void> add(WidgetTester tester, String amount) async {
  await fill(tester, 'envelope-amount', amount);
  await tapKey(tester, 'envelope-save');
}

/// More money for one envelope.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('it says what is there and what is left then, and sends the whole amount ($language)', (tester) async {
      final h = await openForm(tester, language: language);
      expect(saying('6,000'), findsOneWidget);
      await fill(tester, 'envelope-amount', '1500');
      expect(inside('envelope-after', '12,500'), findsOneWidget);
      await tapKey(tester, 'envelope-save');
      expect(h.api.lastBody(route), {
        'envelopes': [
          {'category_id': 'food', 'amount': money(750000)},
        ],
      });
      expect(queryOf(h.api.sent(route).single)['month'], thisMonth);
      expect(byKey('envelope-save'), findsNothing);
      expect(saying(h.s('budgets.envelopes.added', {'name': '\u2068الطعام\u2069'})), findsOneWidget);
      expect(inside('envelope-food', '7,500'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a month to come is filled for itself', (tester) async {
    final h = BudgetHarness(mode: 'envelope');
    h.envelopes['2027-01'] = {'food': (amount: 0, rollover: true)};
    await h.start(tester, openBudgets);
    await tapKey(tester, 'month-after');
    await tapKey(tester, 'envelope-add-food');
    await fill(tester, 'envelope-amount', '100');
    expect(inside('envelope-after', '100'), findsOneWidget, reason: 'nothing is there to share out yet');
    await tapKey(tester, 'envelope-save');
    expect(queryOf(h.api.sent(route).single)['month'], '2027-01');
    expect(h.envelopes['2027-01']!['food']!.amount, 10000);
    expect(h.envelopes[thisMonth]!['food']!.amount, 600000);
  });

  testWidgets('no amount, zero and too much are refused here', (tester) async {
    final h = await openForm(tester);
    await tapKey(tester, 'envelope-save');
    expect(find.text(t('validation.required')), findsOneWidget);
    await add(tester, '0');
    expect(find.text(t('transactions.error.amount')), findsOneWidget);
    await add(tester, '9999999999999');
    expect(find.text(t('amount.too_large')), findsWidgets);
    expect(h.api.sent(route), isEmpty);
  });

  testWidgets('a lost answer is looked up, and what was saved is not added again', (tester) async {
    final h = await openForm(tester);
    h.losesAnswer(route, h.fill);
    await add(tester, '500');
    expect(h.api.sent(route), hasLength(1));
    expect(byKey('envelope-save'), findsNothing);
    expect(inside('envelope-food', '6,500'), findsOneWidget);
  });

  testWidgets('when it did not get there, it says so, and another try sends the same', (tester) async {
    final h = await openForm(tester);
    h.api.on(route, (_) => throw http.ClientException('gone'));
    await add(tester, '500');
    expect(byKey('unsure'), findsOneWidget);
    expect(fieldValue(tester, 'envelope-amount').text, '500');
    h.api.on(route, h.fill);
    await tapKey(tester, 'envelope-save');
    expect(h.api.sent(route).first.body, h.api.sent(route).last.body);
    expect(h.envelopes[thisMonth]!['food']!.amount, 650000);
  });

  testWidgets('somebody else changed the way meanwhile: it is not saved, and the plan is the new one', (tester) async {
    final h = await openForm(tester);
    h.mode = 'category_limit';
    await add(tester, '500');
    expect(find.text(t('budgets.error.mode')), findsOneWidget);
    expect(byKey('envelope-save'), findsNothing);
    await goBack(tester);
    await tapText(tester, t('leave.unsaved'));
    expect(byKey('limit-food'), findsOneWidget);
  });

  testWidgets('what is typed is not lost without a question', (tester) async {
    await openForm(tester);
    await fill(tester, 'envelope-amount', '5');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    expect(fieldValue(tester, 'envelope-amount').text, '5');
  });

  testWidgets('leaving while it is saved tells how it went', (tester) async {
    final h = await openForm(tester);
    final answer = Completer<http.Response>();
    h.api.on(route, (_) => answer.future);
    await fill(tester, 'envelope-amount', '500');
    await tester.tap(byKey('envelope-save'));
    await tester.pump(const Duration(milliseconds: 300));
    await tester.binding.handlePopRoute();
    await tester.pump(const Duration(milliseconds: 500));
    await tester.tap(find.text(t('leave.go')));
    await tester.pump(const Duration(milliseconds: 500));
    answer.complete(FakeApi.error(422, 'validation_failed', 'No.'));
    await tester.pumpAndSettle();
    expect(find.text(t('leave.not_saved', params: {'reason': 'No.'})), findsOneWidget);
  });

  testWidgets('a switch of the workspace closes it', (tester) async {
    final h = await openForm(tester);
    await fill(tester, 'envelope-amount', '5');
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('envelope-save'), findsNothing);
    expect(saying('6,000'), findsNothing);
  });

  testWidgets('somebody else added to it meanwhile: both are in it', (tester) async {
    final h = await openForm(tester);
    h.envelopes[thisMonth]!['food'] = (amount: 800000, rollover: true);
    await add(tester, '500');
    expect(h.envelopes[thisMonth]!['food']!.amount, 850000);
    expect(inside('envelope-food', '8,500'), findsOneWidget);
  });

  testWidgets('the month cannot be read: it says so, and nothing is written', (tester) async {
    final h = await openForm(tester);
    h.api.fails('GET /budgets/status', 500, 'server_error');
    await add(tester, '500');
    expect(inside('form-error', t('budgets.envelopes.not_read')), findsOneWidget);
    expect(h.api.sent(route), isEmpty);
    expect(fieldValue(tester, 'envelope-amount').text, '500');
  });

  testWidgets('it was saved although nobody could say so: trying again adds it no second time', (tester) async {
    for (final meanwhile in [0, 10000]) {
      final h = await openForm(tester);
      h.losesAnswer(route, (request) {
        final answer = h.fill(request);
        h.api.offline = true;
        return answer;
      });
      await add(tester, '500');
      expect(byKey('unsure'), findsOneWidget);
      h.api.offline = false;
      h.envelopes[thisMonth]!['food'] = (amount: 650000 + meanwhile, rollover: true);
      await tapKey(tester, 'envelope-save');
      expect(h.api.sent(route), hasLength(1));
      if (meanwhile == 0) {
        expect(byKey('envelope-save'), findsNothing);
      } else {
        expect(inside('form-error', t('budgets.envelopes.changed')), findsOneWidget);
        expect(saying('6,600'), findsOneWidget);
      }
      await tester.pumpWidget(const SizedBox());
    }
  });

  testWidgets('what was wrong with the amount is said until it is another one', (tester) async {
    await openForm(tester);
    await add(tester, '0');
    expect(find.text(t('transactions.error.amount')), findsOneWidget);
    await fill(tester, 'envelope-amount', '5');
    expect(find.text(t('transactions.error.amount')), findsNothing);
  });
}
