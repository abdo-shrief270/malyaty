import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const record = 'POST /invoices/i1/pay';

void main() {
  /// The payment page of the invoice `i1`: 5,000.00 with Al Nour.
  Future<InvoicesHarness> open(WidgetTester tester, {InvoicesHarness? app, bool small = true}) async {
    final harness = app ?? InvoicesHarness();
    await harness.openInvoiceList(tester, small: small);
    await tapKey(tester, 'invoice-i1');
    await tapKey(tester, 'invoice-pay');
    return harness;
  }

  final paidAll = t('invoices.one.paid_hero', params: {'name': isolate('شركة النور')});
  Finder field(String start) => find.byWidgetPredicate(
    (widget) => widget.key is ValueKey<String> && (widget.key! as ValueKey<String>).value.startsWith(start),
  );
  Future<void> enter(WidgetTester tester, String start, String text) async {
    await tester.ensureVisible(field(start));
    await tester.pumpAndSettle();
    await tester.enterText(find.descendant(of: field(start), matching: find.byType(TextField)), text);
    await tester.pumpAndSettle();
  }

  testWidgets('all that is left goes into the usual account in one tap', (tester) async {
    final app = await open(tester);
    expect(inside('pay-save', '5,000'), findsOneWidget);
    expect(inside('pay-account', 'نقدية البيت'), findsOneWidget);
    int asked(String route) => app.api.sent(route).length;
    final before = [for (final route in _follows) asked(route)];
    final told = <String>{};
    app.container
      ..listen(contactsChangesProvider, (_, _) => told.add('dues'))
      ..listen(transactionChangesProvider, (_, _) => told.add('transactions'))
      ..listen(projectChangesProvider, (_, _) => told.add('projects'));
    await tapKey(tester, 'pay-save');
    expect(app.api.lastBody(record), {'account_id': 'cash', 'amount': money(500000), 'status': 'posted'});
    // Back on the invoice, which is paid.
    expect(byKey('invoice-pay'), findsNothing);
    expect(inside('invoice-hero', paidAll), findsOneWidget);
    expect(told, {'dues', 'transactions', 'projects'});
    await goBack(tester);
    expect(inside('invoice-i1', t('invoices.status.paid')), findsOneWidget);
    for (final (at, route) in _follows.indexed) {
      expect(asked(route), greaterThan(before[at]), reason: route);
    }
  });

  testWidgets('a part of it leaves the rest', (tester) async {
    final app = await open(tester);
    await enter(tester, 'pay-amount', '1500.5');
    await tapKey(tester, 'pay-save');
    expect(app.api.lastBody(record)['amount'], money(150050));
    expect(byKey('invoice-pay'), findsOneWidget);
    expect(inside('invoice-hero', '3,499.50'), findsOneWidget);
  });

  testWidgets('more than is left is said while it is typed', (tester) async {
    final app = await open(tester, app: InvoicesHarness(language: 'en'));
    await enter(tester, 'pay-amount', '5000.01');
    expect(find.textContaining('is left to pay'), findsOneWidget);
    await tapKey(tester, 'pay-save');
    await enter(tester, 'pay-amount', '');
    await tapKey(tester, 'pay-save');
    await enter(tester, 'pay-amount', '0');
    await tapKey(tester, 'pay-save');
    expect(app.api.sent(record), isEmpty);
  });

  testWidgets('somebody recorded a part meanwhile: it says what is left', (tester) async {
    final app = await open(tester);
    app.api.fails(record, 409, 'due_over_settled', details: {'remaining': money(120000)});
    await tapKey(tester, 'pay-save');
    expect(find.textContaining('1,200'), findsOneWidget);
    expect(byKey('pay-save'), findsOneWidget);
  });

  testWidgets('one that takes no payment any more closes the page and says why', (tester) async {
    final app = await open(tester);
    app.put(invoiceJson('i1', number: 'INV-0012', status: 'void'));
    app.api.fails(record, 409, 'invoice_is_void');
    await tapKey(tester, 'pay-save');
    expect(byKey('pay-save'), findsNothing);
    expect(find.text(t('invoices.error.invoice_is_void')), findsOneWidget);
    expect(byKey('invoice-pay'), findsNothing);
  });

  testWidgets('what reached an account of another currency is asked for', (tester) async {
    final app = await open(tester);
    await tapKey(tester, 'pay-account');
    await tapKey(tester, 'pick-dollars');
    await tapKey(tester, 'pay-save');
    expect(app.api.sent(record), isEmpty);
    await enter(tester, 'pay-paid USD', '101.25');
    await tapKey(tester, 'pay-save');
    expect(app.api.lastBody(record), {
      'account_id': 'dollars',
      'amount': money(500000),
      'paid': money(10125, 'USD'),
      'status': 'posted',
    });
  });

  testWidgets('without a rate for the day it asks for one', (tester) async {
    final app = await open(tester);
    await tapKey(tester, 'pay-account');
    await tapKey(tester, 'pick-dollars');
    await enter(tester, 'pay-paid USD', '100');
    app.api.fails(record, 422, 'exchange_rate_missing');
    await tapKey(tester, 'pay-save');
    expect(byKey('rate-USD'), findsOneWidget);
    // Nothing goes out until there is one.
    await tapKey(tester, 'pay-save');
    expect(app.api.sent(record), hasLength(1));
  });

  testWidgets('a day that is still to come makes it wait', (tester) async {
    final app = await open(tester, small: false);
    await tapKey(tester, 'pay-day');
    await tester.tap(find.text('28').last);
    await tester.pumpAndSettle();
    final confirm = find.descendant(of: find.byType(DatePickerDialog), matching: find.byType(TextButton)).last;
    await tester.tap(confirm);
    await tester.pumpAndSettle();
    expect(byKey('pay-ahead'), findsOneWidget);
    await tapKey(tester, 'pay-save');
    expect(app.api.lastBody(record)['status'], 'pending');
    expect(app.api.lastBody(record)['occurred_on'], '2026-12-28');
    // It waits, and is not paid.
    expect(inside('invoice-hero', paidAll), findsNothing);
    expect(inside('invoice-hero', t('invoices.one.owes', params: {'name': isolate('شركة النور')})), findsOneWidget);
  });

  testWidgets('hidden amounts stay hidden until somebody wants to change it', (tester) async {
    final app = await open(tester, app: InvoicesHarness()..hideBalances());
    expect(byKey('pay-amount-hidden'), findsOneWidget);
    expect(find.textContaining('5,000', findRichText: true), findsNothing);
    await tapKey(tester, 'pay-save');
    expect(app.api.lastBody(record)['amount'], money(500000));
  });

  testWidgets('an answer that was lost is found out, and nothing is recorded twice', (tester) async {
    final app = await open(tester);
    app.losesAnswer(record, (request) => app.pay('i1', request));
    await tapKey(tester, 'pay-save');
    expect(app.madePayments, 1);
    expect(byKey('pay-save'), findsNothing);
    expect(inside('invoice-hero', paidAll), findsOneWidget);
  });

  testWidgets('one that never got there is sent again under the same key', (tester) async {
    final app = await open(tester);
    app.losesAnswer(record, null);
    await tapKey(tester, 'pay-save');
    expect(byKey('unsure-look'), findsOneWidget);
    expect(byKey('unsure-again'), findsNothing);
    app.api.on(record, (request) => app.pay('i1', request));
    await tapKey(tester, 'pay-save');
    expect(app.keysOf(record).toSet(), hasLength(1));
    expect(app.madePayments, 1);
    expect(byKey('pay-save'), findsNothing);
  });

  testWidgets('one the API gave up on is recorded anew only when somebody says so', (tester) async {
    final app = await open(tester);
    app.api.fails(record, 500, 'server_error');
    await tapKey(tester, 'pay-save');
    await scrollTo(tester, byKey('unsure-again'));
    app.api.on(record, (request) => app.pay('i1', request));
    await tapKey(tester, 'unsure-again');
    expect(app.keysOf(record).toSet(), hasLength(2));
    expect(app.madePayments, 1);
  });

  testWidgets('asks before a typed amount is lost', (tester) async {
    await open(tester);
    await enter(tester, 'pay-amount', '100');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
    await tester.tap(find.text(t('leave.stay')));
    await tester.pumpAndSettle();
    expect(byKey('pay-save'), findsOneWidget);
  });

  testWidgets('an answer that comes after the workspace changed says nothing there', (tester) async {
    final app = await open(tester);
    final answer = Completer<http.Response>();
    late http.Request asked;
    app.api.on(record, (request) {
      asked = request;
      return answer.future;
    });
    await tester.tap(byKey('pay-save'));
    await tester.pump();
    app.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    answer.complete(app.pay('i1', asked));
    await tester.pumpAndSettle();
    expect(byKey('pay-save'), findsNothing);
    expect(find.textContaining('5,000', findRichText: true), findsNothing);
  });
}

/// What other parts of the app show of a payment.
const _follows = ['GET /accounts', 'GET /invoices/i1', 'GET /invoices'];
