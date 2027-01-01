import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/people_ledger/people_ledger_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';

import 'support.dart';

void main() {
  Future<PeopleHarness> open(WidgetTester tester, String id, {PeopleHarness? app}) async {
    final it = app ?? PeopleHarness();
    await it.start(tester, (context) => openLoan(context, id));
    return it;
  }

  testWidgets('what is left, when, from where, and with whom', (tester) async {
    await open(tester, 'l2', app: PeopleHarness(language: 'en'));
    expect(find.textContaining('600', findRichText: true), findsWidgets);
    await scrollTo(tester, byKey('loan-contact'));
    expect(inside('loan-contact', names['nour']!), findsOneWidget);
    await tapKey(tester, 'loan-account');
    // The transaction it was recorded with.
    expect(find.text(t('transactions.one', language: 'en')), findsOneWidget);
  });

  testWidgets('paid back goes through the payment screen, and everything knows it', (tester) async {
    final app = await open(tester, 'l1');
    final told = <String>{};
    app.container
      ..listen(contactsChangesProvider, (_, _) => told.add('dues'))
      ..listen(transactionChangesProvider, (_, _) => told.add('transactions'));
    await tapKey(tester, 'loan-pay');
    await tapKey(tester, 'payment-save');
    expect(app.api.lastBody('POST /dues/l1/settle')['amount'], money(200000));
    expect(told, {'dues', 'transactions'});
    expect(byKey('loan-pay'), findsNothing);
    expect(app.api.sent('GET /loans/l1').length, greaterThan(1));
  });

  testWidgets('a mistake is cancelled after a question', (tester) async {
    final app = await open(tester, 'l1');
    await tapKey(tester, 'loan-cancel');
    expect(app.api.sent('POST /loans/l1/cancel'), isEmpty);
    expect(find.text(t('people.loan.cancel.text')), findsOneWidget);
    await tapText(tester, t('people.loan.cancel.action'));
    expect(app.keysOf('POST /loans/l1/cancel').single, isNotEmpty);
    expect(find.text(t('people.loan.cancel.done')), findsOneWidget);
    expect(byKey('loan-cancel'), findsNothing);
    expect(byKey('loan-pay'), findsNothing);
  });

  testWidgets('a lost answer to cancelling is found out', (tester) async {
    final app = await open(tester, 'l1');
    final cancelled = app.loanOf('l1')!;
    app.losesAnswer('POST /loans/l1/cancel', (_) {
      app.putLoan(loanJson('l1', status: 'cancelled'));
      return FakeApi.jsonResponse({'data': cancelled});
    });
    await tapKey(tester, 'loan-cancel');
    await tapText(tester, t('people.loan.cancel.action'));
    expect(find.text(t('people.loan.cancel.done')), findsOneWidget);
    expect(byKey('form-error'), findsNothing);
  });

  testWidgets('one that never got there says that nobody knows, and keeps its key', (tester) async {
    final app = await open(tester, 'l1');
    app.losesAnswer('POST /loans/l1/cancel', (_) => FakeApi.error(404, 'x', 'x'));
    await tapKey(tester, 'loan-cancel');
    await tapText(tester, t('people.loan.cancel.action'));
    expect(inside('form-error', t('contacts.error.maybe_done')), findsOneWidget);
    await tapKey(tester, 'loan-cancel');
    await tapText(tester, t('people.loan.cancel.action'));
    expect(app.keysOf('POST /loans/l1/cancel').toSet(), hasLength(1));
  });

  testWidgets('something is paid of it: why it cannot be cancelled', (tester) async {
    await open(tester, 'l2');
    await scrollTo(tester, byKey('loan-why-not'));
    expect(inside('loan-why-not', t('people.loan.cancel.not.paid')), findsOneWidget);
    expect(byKey('loan-cancel'), findsNothing);
  });

  testWidgets('a payment by mistake is taken off', (tester) async {
    final app = await open(tester, 'l1');
    await tapKey(tester, 'loan-pay');
    await tapKey(tester, 'payment-save');
    await tapKey(tester, 'payment-remove-p1');
    await tapText(tester, t('dues.payment.remove'));
    expect(app.api.sent('DELETE /dues/l1/payments/p1'), hasLength(1));
    await scrollTo(tester, byKey('loan-cancel'));
  });

  testWidgets('recorded in an account of somebody else: it says so and leads nowhere', (tester) async {
    final app = PeopleHarness()..putLoan(loanJson('l1', hidden: true));
    await open(tester, 'l1', app: app);
    await scrollTo(tester, byKey('loan-account'));
    expect(inside('loan-account', t('people.loan.hidden')), findsOneWidget);
    await tapKey(tester, 'loan-account');
    expect(find.text(t('transactions.one')), findsNothing);
    await scrollTo(tester, byKey('loan-why-not'));
    expect(inside('loan-why-not', t('people.loan.cancel.not.hidden')), findsOneWidget);
  });

  testWidgets('a change goes to what is owed, and is seen here', (tester) async {
    final app = await open(tester, 'l1');
    await tapKey(tester, 'loan-edit');
    await fill(tester, 'due-title', 'سلفة السيارة');
    await tapKey(tester, 'due-save');
    expect(app.api.lastBody('PATCH /dues/l1'), {'title': 'سلفة السيارة'});
    expect(find.text('سلفة السيارة'), findsOneWidget);
  });

  testWidgets('whoever only looks sees no button', (tester) async {
    await open(tester, 'l1', app: PeopleHarness(permissions: lookingRights));
    for (final key in ['loan-pay', 'loan-edit', 'loan-cancel', 'loan-why-not']) {
      expect(byKey(key), findsNothing, reason: key);
    }
  });

  testWidgets('one that is gone says so', (tester) async {
    final app = PeopleHarness();
    app.loans = [];
    await open(tester, 'l1', app: app);
    expect(find.text(t('people.loan.gone')), findsOneWidget);
  });

  group('the way there', () {
    testWidgets('from what somebody owes', (tester) async {
      final app = PeopleHarness();
      await app.start(tester, (context) => openDue(context, 'l1'));
      await tapText(tester, t('people.loan.open'));
      expect(app.api.sent('GET /loans/l1'), isNotEmpty);
      expect(byKey('loan-account'), findsOneWidget);
    });

    Future<PeopleHarness> held(WidgetTester tester, {List<String> permissions = peopleRights}) async {
      final app = PeopleHarness(permissions: permissions);
      app.change('e1', {
        'contact': {'id': 'mona', 'name': names['mona']},
        'in_use_by': {'module': 'people_ledger', 'message': 'سجّلته سلفة.'},
      });
      await app.start(tester, (context) => openTransaction(context, 'e1'));
      return app;
    }

    testWidgets('from its transaction, which says which loan it is when it is asked', (tester) async {
      final app = await held(tester);
      expect(app.api.sent('GET /loans'), isEmpty);
      // What is held cannot be split.
      expect(byKey('entry-share'), findsNothing);
      await tapKey(tester, 'entry-holder');
      expect(app.api.sent('GET /loans').single.url.queryParameters['filter[contact_id]'], 'mona');
      expect(byKey('loan-account'), findsOneWidget);
    });

    testWidgets('it is not there any more, or the API does not answer', (tester) async {
      final app = await held(tester);
      app.loans = [];
      await tapKey(tester, 'entry-holder');
      expect(inside('holder-error', t('transactions.holder.missing')), findsOneWidget);
      app.api.offline = true;
      await tapKey(tester, 'entry-holder');
      expect(byKey('holder-error'), findsOneWidget);
      expect(find.text(t('transactions.holder.missing')), findsNothing);
    });

    testWidgets('not for whoever may not see loans', (tester) async {
      await held(tester, permissions: [...peopleRights.where((it) => !it.startsWith('people_ledger.'))]);
      expect(byKey('entry-held'), findsOneWidget);
      expect(byKey('entry-holder'), findsNothing);
    });
  });
}
