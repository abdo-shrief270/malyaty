import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/people_ledger/people_ledger_feature.dart';

import 'support.dart';

const lend = 'POST /loans';

void main() {
  Future<PeopleHarness> open(WidgetTester tester, {PeopleHarness? app, bool small = true}) async {
    final it = app ?? PeopleHarness();
    await it.pump(tester, small: small);
    await tapKey(tester, 'nav-people');
    await tapKey(tester, 'people-lend');
    return it;
  }

  Future<void> pick(WidgetTester tester, String id) async {
    await tapKey(tester, 'loan-person');
    await tester.tap(find.text(names[id]!).last);
    await tester.pumpAndSettle();
  }

  Future<void> fillIn(WidgetTester tester, {String amount = '2000', String who = 'omar'}) async {
    await fill(tester, 'loan-amount', amount);
    await pick(tester, who);
  }

  testWidgets('lent from the usual account today, in a few taps, and the list knows it', (tester) async {
    final app = await open(tester);
    await fillIn(tester);
    await tapKey(tester, 'loan-save');
    expect(app.api.lastBody(lend), {
      'direction': 'lent',
      'contact_id': 'omar',
      'amount': money(200000),
      'account_id': 'cash',
    });
    expect(app.keysOf(lend).single, isNotEmpty);
    // Back among the people, with the new one.
    await scrollTo(tester, byKey('person-omar-receivable'));
    expect(inside('person-omar-receivable', '2,000'), findsWidgets);
  });

  testWidgets('what happens follows what is typed, in both directions', (tester) async {
    await open(tester, app: PeopleHarness(language: 'en'));
    expect(inside('happens', t('people.lend.happens.start', language: 'en')), findsOneWidget);
    await fill(tester, 'loan-amount', '2000');
    expect(words('happens'), contains('goes down by EGP 2,000'));
    expect(words('happens'), contains('You are owed EGP 2,000'));
    await pick(tester, 'omar');
    expect(words('happens'), contains('${names['omar']} owes you EGP 2,000'));
    expect(words('happens'), contains('does not count as spending'));
    await tapKey(tester, 'way-borrowed');
    expect(words('happens'), contains('goes up by EGP 2,000'));
    expect(words('happens'), contains('You owe ${names['omar']} EGP 2,000'));
    expect(words('happens'), contains('does not count as income'));
  });

  testWidgets('an old loan moves nothing and may be in any currency', (tester) async {
    final app = await open(tester);
    await tapKey(tester, 'way-borrowed');
    await tapKey(tester, 'loan-old');
    expect(byKey('from-account'), findsNothing);
    expect(byKey('from-day'), findsNothing);
    await fillIn(tester, amount: '350.5');
    await tapKey(tester, 'loan-more');
    await fill(tester, 'loan-note', '  للسيارة ');
    await tapKey(tester, 'loan-save');
    expect(app.api.lastBody(lend), {
      'direction': 'borrowed',
      'contact_id': 'omar',
      'amount': money(35050),
      'notes': 'للسيارة',
    });
  });

  testWidgets('whoever may not record in an account can still write it down', (tester) async {
    final app = await open(
      tester,
      app: PeopleHarness(permissions: [...peopleRights.where((it) => it != 'transactions.create')]),
    );
    expect(byKey('loan-old'), findsNothing);
    await scrollTo(tester, byKey('only-old'));
    await fillIn(tester);
    await tapKey(tester, 'loan-save');
    expect(app.api.lastBody(lend).containsKey('account_id'), isFalse);
  });

  testWidgets('what is missing is said, and nothing is sent', (tester) async {
    final app = await open(tester);
    await tapKey(tester, 'loan-save');
    expect(find.text(t('people.form.missing.contact')), findsOneWidget);
    expect(inside('loan-amount', t('validation.required')), findsOneWidget);
    await fill(tester, 'loan-amount', '0');
    await tapKey(tester, 'loan-save');
    expect(inside('loan-amount', t('dues.amount_positive')), findsOneWidget);
    expect(app.api.sent(lend), isEmpty);
  });

  testWidgets('a private account: what the others see is said, where there are others', (tester) async {
    final app = PeopleHarness()..members = 2;
    app.places = [accountJson('wallet', 'محفظتي', type: 'wallet', private: true)];
    await open(tester, app: app);
    await scrollTo(tester, byKey('others-see'));
    await leave(tester);

    final alone = PeopleHarness()..places = app.places;
    await open(tester, app: alone);
    expect(byKey('others-see'), findsNothing);
  });

  testWidgets('a refusal is said in words, and what is typed stays', (tester) async {
    final app = await open(tester);
    app.api.fails(lend, 409, 'loan_needs_approval');
    await fillIn(tester);
    await tapKey(tester, 'loan-save');
    expect(inside('form-error', t('people.error.needs_approval')), findsOneWidget);
    app.api.on(
      lend,
      (_) => FakeApi.error(422, 'validation_failed', 'No.', {
        'fields': {
          'notes': ['ملاحظة غير مقبولة.'],
        },
      }),
    );
    await tapKey(tester, 'loan-save');
    // It is folded open, or nobody would see what is wrong.
    expect(find.text('ملاحظة غير مقبولة.'), findsOneWidget);
    expect(inside('loan-person', names['omar']!), findsOneWidget);
  });

  testWidgets('what was wrong with a field is said until it is corrected', (tester) async {
    final app = await open(tester);
    app.api.on(
      lend,
      (_) => FakeApi.error(422, 'validation_failed', 'No.', {
        'fields': {
          'amount': ['مبلغ غير مقبول.'],
          'notes': ['ملاحظة غير مقبولة.'],
        },
      }),
    );
    await fillIn(tester);
    await tapKey(tester, 'loan-save');
    expect(inside('loan-amount', 'مبلغ غير مقبول.'), findsOneWidget);
    await fill(tester, 'loan-amount', '90');
    expect(find.text('مبلغ غير مقبول.'), findsNothing);
    expect(find.text('ملاحظة غير مقبولة.'), findsOneWidget);
  });

  testWidgets('no rate for the day: it is asked for', (tester) async {
    final app = PeopleHarness();
    app.places = [accountJson('dollars', 'توفير بالدولار', currency: 'USD')];
    await open(tester, app: app);
    app.api.fails(lend, 422, 'exchange_rate_missing');
    await fillIn(tester, amount: '100');
    await tapKey(tester, 'loan-save');
    expect(app.api.lastBody(lend)['amount'], money(10000, 'USD'));
    expect(find.text(t('transactions.rate_needed')), findsOneWidget);
    await tapKey(tester, 'loan-save');
    expect(app.api.sent(lend), hasLength(1), reason: 'the same would be refused again');
  });

  testWidgets('a lost answer is said, and sent again as it is it is not recorded twice', (tester) async {
    final app = await open(tester);
    app.losesAnswer(lend, app.lend);
    await fillIn(tester);
    await tapKey(tester, 'loan-save');
    expect(inside('form-error', t('people.lend.unsure.lost')), findsOneWidget);
    expect(byKey('unsure-again'), findsNothing);
    await tapKey(tester, 'loan-save');
    expect(app.keysOf(lend).toSet(), hasLength(1));
    expect(app.recorded, 1);
    expect(byKey('loan-save'), findsNothing);
  });

  testWidgets('it stays said that the first may be recorded, also after a refusal of the second', (tester) async {
    final app = await open(tester);
    app.losesAnswer(lend, app.lend);
    await fillIn(tester);
    await tapKey(tester, 'loan-save');
    app.api.fails(lend, 409, 'loan_needs_approval');
    await fill(tester, 'loan-amount', '90000');
    await tapKey(tester, 'loan-save');
    expect(find.text(t('people.error.needs_approval')), findsOneWidget);
    expect(find.text(t('people.lend.unsure.lost')), findsOneWidget);
  });

  testWidgets('one the API gave up on: look first, and only then record it anew', (tester) async {
    final app = await open(tester);
    app.api.fails(lend, 500, 'server_error');
    await fillIn(tester);
    await tapKey(tester, 'loan-save');
    expect(inside('form-error', t('people.lend.unsure.stuck')), findsOneWidget);
    await tapKey(tester, 'unsure-look');
    expect(byKey('people-totals'), findsOneWidget);
    await goBack(tester);
    // What was typed is still there.
    expect(inside('loan-person', names['omar']!), findsOneWidget);
    app.api.on(lend, app.lend);
    await tapKey(tester, 'unsure-again');
    expect(app.keysOf(lend).toSet(), hasLength(2));
    expect(app.recorded, 1);
  });

  testWidgets('leaving asks first once something is typed', (tester) async {
    await open(tester);
    await goBack(tester);
    expect(byKey('people-lend'), findsOneWidget);
    await tapKey(tester, 'people-lend');
    await fill(tester, 'loan-amount', '5');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tester.tap(find.text(t('leave.stay')));
    await tester.pumpAndSettle();
    expect(byKey('loan-save'), findsOneWidget);
  });

  testWidgets('whoever left before the answer is told what came of it', (tester) async {
    final app = await open(tester);
    await fillIn(tester);
    final answer = Completer<http.Response>();
    app.api.on(lend, (_) => answer.future);
    await tester.tap(byKey('loan-save'));
    await tester.pump();
    await tester.binding.handlePopRoute();
    await tester.pump(const Duration(seconds: 1));
    await tester.tap(find.text(t('leave.go')));
    await tester.pump(const Duration(seconds: 1));
    answer.complete(FakeApi.error(500, 'server_error', 'x'));
    await tester.pumpAndSettle();
    expect(find.text(t('people.lend.unsure.stuck')), findsOneWidget);
  });

  testWidgets('an answer that comes after the workspace changed says nothing there', (tester) async {
    final app = await open(tester);
    await fillIn(tester);
    final answer = Completer<http.Response>();
    late http.Request asked;
    app.api.on(lend, (request) {
      asked = request;
      return answer.future;
    });
    await tester.tap(byKey('loan-save'));
    await tester.pump();
    app.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    answer.complete(app.lend(asked));
    await tester.pumpAndSettle();
    expect(byKey('loan-save'), findsNothing);
    expect(find.textContaining(names['omar']!, findRichText: true), findsNothing);
  });

  testWidgets('a person is given by whoever opens it', (tester) async {
    final app = PeopleHarness(permissions: lookingRights);
    await app.start(tester, (context) => lendMoney(context));
    // Without the right to, the form is not there.
    expect(byKey('loan-save'), findsNothing);
  });
}
