import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/budgets/budgets_feature.dart';
import 'package:malyaty/features/budgets/presentation/setup_screen.dart';

import 'support.dart';

const way = 'PUT /workspace/budget-mode';
const limits = 'PUT /budgets/category-limits';
const fillings = 'PUT /envelopes';

Future<BudgetHarness> openSetup(WidgetTester tester, BudgetHarness h) async {
  await h.start(tester, openBudgets);
  unawaited(openBudgetSetup(tester.element(byKey('month'))));
  await tester.pumpAndSettle();
  return h;
}

/// The key of the field of [category] in one of the two ways with rows.
String field(String category, {String way = 'limits', int round = 0}) => 'amount-$way-$category-$round';

Future<void> save(WidgetTester tester) => tapKey(tester, 'plan-save');

Future<void> agree(WidgetTester tester) => tapText(tester, t('budgets.setup.change'));

/// What was sent to [route] the last time, by category.
Map<String, Object?> sent(BudgetHarness h, String route) => {
  for (final row in (h.api.lastBody(route).values.single as List).cast<Map<String, dynamic>>())
    row['category_id'] as String: (row['amount'] as Map?)?['amount'],
};

List<String> order(BudgetHarness h) => [
  for (final request in h.api.requests)
    if (request.method == 'PUT') request.url.path.split('/').last,
];

/// How the workspace plans, and the plan itself.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('a first plan: the way, and then its limits ($language)', (tester) async {
      final h = await openSetup(tester, BudgetHarness(language: language, mode: 'none')..budgets = []);
      // Money went to food last month, and its name stands by the field.
      expect(queryOf(h.api.sent('GET /reports/by-category').single), {
        'from': '2026-11-01',
        'to': '2026-11-30',
        'type': 'expense',
      });
      await scrollTo(tester, byKey(field('food')));
      expect(saying('5,650'), findsOneWidget);
      expect(byKey(field('home')), findsNothing);
      await fill(tester, field('food'), '6000');
      await tapKey(tester, 'carry-over');
      await save(tester);
      // Nothing was planned, so there is nothing to ask.
      expect(order(h), ['budget-mode', 'category-limits']);
      expect(h.api.lastBody(way), {'mode': 'category_limit'});
      expect(h.api.lastBody(limits), {
        'limits': [
          {
            'category_id': 'food',
            'amount': money(600000),
            'rollover': true,
            'alert_thresholds': [80, 100],
          },
        ],
      });
      expect(find.text(h.s('budgets.setup.saved')), findsOneWidget);
      expect(byKey('limit-food'), findsOneWidget);
      expect(byKey('change-plan'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('envelopes say what is still to share out while they are filled ($language)', (tester) async {
      final h = await openSetup(tester, BudgetHarness(language: language, mode: 'envelope')..fromBefore = 10000);
      expect(inside('to-share', '14,100'), findsOneWidget);
      await fill(tester, field('food', way: 'envelopes'), '21000');
      expect(inside('to-share', h.s('budgets.envelopes.too_much')), findsOneWidget);
      expect(inside('to-share', '900'), findsOneWidget);
      await fill(tester, field('food', way: 'envelopes'), '7000');
      await save(tester);
      expect(order(h), ['envelopes']);
      expect(queryOf(h.api.sent(fillings).single)['month'], thisMonth);
      expect(sent(h, fillings), {'food': 700000}, reason: 'only what changed');
      expect(tester.takeException(), isNull);
    });

    testWidgets('the parts of the income have to add up to 100 ($language)', (tester) async {
      final h = await openSetup(tester, BudgetHarness(language: language, mode: 'percentage'));
      await fill(tester, 'target-needs', '٦٠');
      expect(saying('13,200'), findsOneWidget);
      expect(inside('percent-sum', '110'), findsOneWidget);
      await save(tester);
      expect(h.api.sent(way), isEmpty);
      await fill(tester, 'target-wants', 'x');
      await save(tester);
      expect(find.text(h.s('budgets.setup.whole')), findsWidgets);
      await fill(tester, 'target-wants', '20');
      expect(inside('percent-sum', h.s('budgets.setup.sum_ok')), findsOneWidget);
      await save(tester);
      expect(h.api.lastBody(way), {
        'mode': 'percentage',
        'targets': {'needs': 60, 'wants': 20, 'savings': 20},
      });
      expect(find.text(h.s('budgets.setup.saved')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a limit is taken out, brought back and added', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await tapKey(tester, 'take-out-food');
    await tapKey(tester, 'take-out-home');
    expect(byKey(field('food')), findsNothing);
    await scrollTo(tester, byKey('plan-out'));
    await tapKey(tester, 'bring-back-home');
    await tapKey(tester, 'add-category');
    await tapText(tester, 'مقاهٍ');
    await fill(tester, field('cafes'), '300');
    await save(tester);
    expect(sent(h, limits), {'groceries': 200000, 'fees': 50000, 'home': 150000, 'cafes': 30000});
    expect(order(h), ['category-limits'], reason: 'the way is the same');
    expect(byKey('limit-food'), findsNothing);
    expect(
      h.budgets.where((budget) => budget['scope_type'] == 'project'),
      hasLength(2),
      reason: 'projects keep theirs',
    );
  });

  testWidgets('what is typed stays in its field when the row above goes', (tester) async {
    await openSetup(tester, BudgetHarness());
    await fill(tester, field('home'), '1234');
    await tapKey(tester, 'take-out-food');
    await scrollTo(tester, byKey(field('home')));
    expect(fieldValue(tester, field('home')).text, '1234');
  });

  testWidgets('another way is asked first, and nothing is sent after a no', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await tapKey(tester, 'way-envelopes');
    await fill(tester, field('food', way: 'envelopes'), '6000');
    await save(tester);
    expect(find.text(t('budgets.setup.change_title')), findsOneWidget);
    await tapText(tester, t('common.cancel'));
    expect(order(h), isEmpty);
    await save(tester);
    await agree(tester);
    expect(order(h), ['budget-mode', 'envelopes']);
    expect(h.api.sent(fillings).single.url.path, endsWith('/envelopes'));
    expect(byKey('envelope-food'), findsOneWidget);
    // The capabilities say the new way, so nothing of an earlier time is pointed at.
    expect(byKey('other-way'), findsNothing);
  });

  testWidgets('limits of an earlier time that are back are kept, and named', (tester) async {
    final h = BudgetHarness(mode: 'envelope');
    h
      ..budgets = []
      ..sleeping = [h.limit('home', 150000), h.limit('food', 111)];
    await openSetup(tester, h);
    await tapKey(tester, 'way-limits');
    await fill(tester, field('food'), '6000');
    await save(tester);
    await agree(tester);
    expect(sent(h, limits), {'food': 600000, 'home': 150000});
    expect(saying('\u2068البيت\u2069'), findsOneWidget);
  });

  testWidgets('the second call fails: the way holds, what is typed stays, and only it is sent again', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await tapKey(tester, 'way-envelopes');
    await fill(tester, field('food', way: 'envelopes'), '6000');
    h.api.fails(fillings, 500, 'server_error');
    await save(tester);
    await agree(tester);
    expect(byKey('setup-half'), findsOneWidget);
    h.api.on(fillings, h.fill);
    await save(tester);
    expect(find.text(t('budgets.setup.change_title')), findsNothing);
    expect(order(h), ['budget-mode', 'envelopes', 'envelopes']);
    expect(h.envelopes[thisMonth]!['food']!.amount, 600000);
    expect(byKey('plan-save'), findsNothing);
  });

  testWidgets('a lost answer about the way is looked up, and it goes on', (tester) async {
    final h = await openSetup(tester, BudgetHarness(mode: 'percentage'));
    await tapKey(tester, 'way-limits');
    await fill(tester, field('food'), '6000');
    h.losesAnswer(way, h.setWay);
    await save(tester);
    await agree(tester);
    expect(order(h), ['budget-mode', 'category-limits']);
    expect(byKey('plan-save'), findsNothing);
  });

  testWidgets('a lost answer about the amounts is looked up, and is no failure when they are there', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await fill(tester, field('food'), '7000');
    await tapKey(tester, 'alert-near');
    h.losesAnswer(limits, h.saveLimits);
    await save(tester);
    expect(order(h), ['category-limits']);
    expect(find.text(t('budgets.setup.saved')), findsOneWidget);

    await waitForMessage(tester);
    await tapKey(tester, 'change-plan');
    await fill(tester, field('food'), '8000');
    h.api.on(limits, (_) => throw http.ClientException('gone'));
    await save(tester);
    expect(byKey('form-error'), findsOneWidget);
    expect(fieldValue(tester, field('food')).text, '8000');
  });

  testWidgets('somebody else chose another way meanwhile: saving again asks, and goes on from there', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await fill(tester, field('food'), '7000');
    h.mode = 'percentage';
    await save(tester);
    expect(inside('form-error', t('budgets.error.mode')), findsOneWidget);
    await save(tester);
    await agree(tester);
    expect(order(h), ['category-limits', 'budget-mode', 'category-limits']);
    expect(sent(h, limits)['food'], 700000);
  });

  testWidgets('an amount that is refused is named at its field', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    h.api.on(
      limits,
      (_) => FakeApi.error(422, 'validation_failed', 'No.', {
        'fields': {
          'limits.1.amount.amount': ['هذا المبلغ كثير.'],
        },
      }),
    );
    await fill(tester, field('food'), '7000');
    await save(tester);
    await scrollTo(tester, byKey(field('groceries')));
    expect(inside(field('groceries'), 'هذا المبلغ كثير.'), findsOneWidget);
    expect(inside(field('food'), 'هذا المبلغ كثير.'), findsNothing);
  });

  testWidgets('what is missing or no amount is said before anything is sent', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await fill(tester, field('food'), '');
    await fill(tester, field('groceries'), '0');
    await fill(tester, field('home'), '1.2.3');
    await save(tester);
    await scrollTo(tester, byKey(field('food')));
    expect(inside(field('food'), t('budgets.setup.missing_or_out')), findsOneWidget);
    await scrollTo(tester, byKey(field('groceries')));
    expect(inside(field('groceries'), t('transactions.error.amount')), findsOneWidget);
    await scrollTo(tester, byKey(field('home')));
    expect(inside(field('home'), t('amount.number')), findsOneWidget);
    expect(inside('form-error', t('budgets.setup.check')), findsOneWidget);
    expect(order(h), isEmpty);
  });

  testWidgets('a plan without any amount is not saved', (tester) async {
    final h = await openSetup(tester, BudgetHarness(mode: 'none')..budgets = []);
    await save(tester);
    expect(inside('form-error', t('budgets.setup.nothing')), findsOneWidget);
    expect(order(h), isEmpty);
  });

  testWidgets('who only fills envelopes sees those, and no way to choose', (tester) async {
    final h = BudgetHarness(mode: 'envelope', permissions: planFillerRights);
    await h.start(tester, openBudgets);
    await tapKey(tester, 'change-plan');
    expect(byKey('way-limits'), findsNothing);
    expect(find.text(t('budgets.setup.title_envelopes')), findsWidgets);
    await tapKey(tester, 'take-out-fees');
    await save(tester);
    expect(sent(h, fillings), {'fees': null});
    expect(h.api.sent('GET /reports/by-category'), isEmpty);

    h.mode = 'category_limit';
    unawaited(openBudgetSetup(tester.element(byKey('month'))));
    await tester.pumpAndSettle();
    expect(byKey('setup-elsewhere'), findsOneWidget);
    expect(byKey('plan-save'), findsNothing);
  });

  testWidgets('who only fills envelopes cannot go on once they are not the way any more', (tester) async {
    final h = BudgetHarness(mode: 'envelope', permissions: planFillerRights);
    await openSetup(tester, h);
    await fill(tester, field('food', way: 'envelopes'), '7000');
    h.mode = 'category_limit';
    await save(tester);
    expect(byKey('setup-elsewhere'), findsOneWidget);
    expect(byKey('plan-save'), findsNothing);
    expect(order(h), ['envelopes']);
    await goBack(tester);
    expect(byKey('limit-food'), findsOneWidget);
  });

  testWidgets('it opens without the spending of last month, and not without the plan', (tester) async {
    final h = BudgetHarness();
    h.api.fails('GET /reports/by-category', 500, 'server_error');
    await openSetup(tester, h);
    expect(byKey(field('food')), findsOneWidget);
    expect(find.text(t('budgets.setup.last_month_none')), findsNothing);
    await goBack(tester);
    h.api.fails('GET /budgets/status', 500, 'server_error');
    await tapKey(tester, 'change-plan');
    expect(byKey('plan-save'), findsNothing);
    h.api.json('GET /budgets/status', {'data': h.status(thisMonth)});
    await tapText(tester, t('common.try_again'));
    expect(byKey('plan-save'), findsOneWidget);
  });

  testWidgets('what is typed is not lost without a question', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await fill(tester, field('food'), '1');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.unsaved'));
    expect(byKey('plan-save'), findsNothing);
    expect(order(h), isEmpty);
    await tapKey(tester, 'change-plan');
    await goBack(tester);
    expect(byKey('plan-save'), findsNothing, reason: 'nothing was typed');
  });

  testWidgets('left while it is saved, both calls are made and it tells how it went', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await tapKey(tester, 'way-envelopes');
    await fill(tester, field('food', way: 'envelopes'), '6000');
    final answer = Completer<void>();
    h.api.on(way, (request) async {
      await answer.future;
      return h.setWay(request);
    });
    await save(tester);
    await tester.tap(find.text(t('budgets.setup.change')));
    await tester.pump(const Duration(milliseconds: 500));
    await tester.binding.handlePopRoute();
    await tester.pump(const Duration(milliseconds: 500));
    await tester.tap(find.text(t('leave.go')));
    await tester.pump(const Duration(milliseconds: 500));
    answer.complete();
    await tester.pumpAndSettle();
    expect(order(h), ['budget-mode', 'envelopes']);
    expect(find.text(t('budgets.setup.saved')), findsOneWidget);
    expect(byKey('envelope-food'), findsOneWidget);
  });

  testWidgets('after a switch of the workspace the second call is not made in the other one', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    await tapKey(tester, 'way-envelopes');
    await fill(tester, field('food', way: 'envelopes'), '6000');
    final answer = Completer<void>();
    h.api.on(way, (request) async {
      await answer.future;
      return h.setWay(request);
    });
    await save(tester);
    await tester.tap(find.text(t('budgets.setup.change')));
    await tester.pump(const Duration(milliseconds: 500));
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    answer.complete();
    await tester.pumpAndSettle();
    expect(order(h), ['budget-mode']);
    expect(byKey('plan-save'), findsNothing);
    expect(find.text(t('budgets.setup.saved')), findsNothing);
  });

  testWidgets('saved amounts stay hidden until they are asked for', (tester) async {
    final h = await openSetup(tester, BudgetHarness()..hideBalances());
    expect(byKey(field('food')), findsNothing);
    expect(find.textContaining('6,000', findRichText: true), findsNothing);
    await tapKey(tester, 'amount-hidden-food');
    expect(fieldValue(tester, field('food')).text, '6,000');
    await save(tester);
    expect(jsonDecode(h.api.sent(limits).single.body), isNotEmpty);
  });

  testWidgets('the first field that is wrong comes into sight, and is red until it is corrected', (tester) async {
    final h = await openSetup(tester, BudgetHarness());
    bool isSeen(String key) => byKey(key).hitTestable().evaluate().isNotEmpty;
    await fill(tester, field('food'), '');
    await scrollTo(tester, byKey('add-category'));
    expect(isSeen(field('food')), isFalse);
    await save(tester);
    expect(isSeen(field('food')), isTrue);
    expect(byKey('form-error'), findsOneWidget);
    await fill(tester, field('food'), '7000');
    expect(byKey('form-error'), findsNothing);

    h.api.on(
      limits,
      (_) => FakeApi.error(422, 'validation_failed', 'No.', {
        'fields': {
          'limits.0.amount.amount': ['هذا المبلغ كثير.'],
        },
      }),
    );
    await scrollTo(tester, byKey('add-category'));
    await save(tester);
    expect(isSeen(field('food')), isTrue);
    expect(find.text('هذا المبلغ كثير.'), findsOneWidget);
    await fill(tester, field('groceries'), '1');
    expect(find.text('هذا المبلغ كثير.'), findsOneWidget);
    await fill(tester, field('food'), '6000');
    expect(find.text('هذا المبلغ كثير.'), findsNothing);
  });

  testWidgets('what was spent is asked of the month before the one that runs in the workspace', (tester) async {
    final h = BudgetHarness();
    h.api.on('GET /budgets/status', (_) => FakeApi.jsonResponse({'data': h.status('2027-01')}));
    await openSetup(tester, h);
    final asked = queryOf(h.api.sent('GET /reports/by-category').single);
    expect((asked['from'], asked['to']), ('2026-12-01', '2026-12-31'));
  });
}
