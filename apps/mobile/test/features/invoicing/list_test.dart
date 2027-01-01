import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/invoicing/invoicing_feature.dart';
import 'package:material_ui/material_ui.dart' show SizedBox;

import '../../support/fixtures.dart' show capabilitiesJson;
import 'support.dart';

List<String> _shown() => [
  for (final element in find.byWidgetPredicate((w) => '${w.key}'.startsWith("[<'invoice-i")).evaluate())
    '${element.widget.key}'.replaceAll(RegExp(r"[\[\]<>']|invoice-"), ''),
];

void main() {
  testWidgets('the list tells who owes, how far each is and what it comes to', (tester) async {
    final app = InvoicesHarness();
    await app.openInvoiceList(tester, small: false);
    expect(_shown(), ['i1', 'i2', 'i3', 'i4', 'i5']);
    expect(inside('invoices-totals', t('invoices.waiting')), findsOneWidget);
    expect(inside('invoices-totals', '7,000'), findsOneWidget);
    expect(inside('invoices-totals', '2,000'), findsOneWidget);
    expect(inside('invoice-i1', 'شركة النور'), findsOneWidget);
    expect(inside('invoice-i1', 'INV-0012'), findsOneWidget);
    expect(inside('invoice-i1', t('invoices.status.sent')), findsOneWidget);
    // Three days is counted as Arabic does.
    expect(inside('invoice-i2', t('invoices.days_late.few', params: {'count': 3})), findsOneWidget);
    expect(inside('invoice-i3', t('invoices.status.draft')), findsOneWidget);
    expect(inside('invoice-i4', t('invoices.status.paid')), findsOneWidget);
    expect(inside('invoice-i5', t('invoices.status.void')), findsOneWidget);
  });

  testWidgets('a chip and a search ask the API, and the way back shows all of them again', (tester) async {
    final app = InvoicesHarness(language: 'en');
    await app.openInvoiceList(tester, small: false);
    await tapKey(tester, 'invoices-late');
    expect(_shown(), ['i2']);
    // The totals stay those of all invoices.
    expect(inside('invoices-totals', '7,000'), findsOneWidget);
    await tapKey(tester, 'invoices-drafts');
    expect(app.api.sent('GET /invoices').last.url.queryParameters['filter[status]'], 'draft');
    await search(tester, 'invoices-search', 'nobody');
    expect(_shown(), isEmpty);
    expect(find.textContaining('nobody'), findsWidgets);
    await tester.tap(find.text(t('invoices.show_all', language: 'en')));
    await tester.pumpAndSettle();
    expect(_shown(), hasLength(5));
  });

  testWidgets('the next page comes under the first, and is still there after it failed once', (tester) async {
    final app = InvoicesHarness()..invoicePageSize = 3;
    await app.openInvoiceList(tester, small: false);
    expect(_shown(), hasLength(3));
    app.api.offline = true;
    await tapKey(tester, 'feed-more');
    expect(_shown(), hasLength(3));
    app.api.offline = false;
    await tapKey(tester, 'feed-more');
    expect(_shown(), hasLength(5));
    expect(byKey('feed-more'), findsNothing);
  });

  testWidgets('without one invoice it offers to write the first', (tester) async {
    final app = InvoicesHarness()..invoices = [];
    await app.openInvoiceList(tester);
    await scrollTo(tester, find.text(t('invoices.empty')));
    await tester.tap(byKey('invoices-add'));
    await tester.pumpAndSettle();
    expect(byKey('form-client'), findsOneWidget);
  });

  testWidgets('a viewer sees invoices and can write none', (tester) async {
    final app = InvoicesHarness(permissions: seeingRights)..invoices = [];
    await app.openInvoiceList(tester);
    expect(find.text(t('invoices.empty_viewer')), findsOneWidget);
    expect(byKey('invoices-add'), findsNothing);
  });

  testWidgets('a failure is said with a way to try again, and a refusal without', (tester) async {
    final app = InvoicesHarness()..api.fails('GET /invoices', 500, 'server_error');
    await app.openInvoiceList(tester);
    expect(find.text(t('common.try_again')), findsOneWidget);
    app.api.on('GET /invoices', (_) => FakeApi.error(403, 'forbidden', 'No.'));
    await tester.tap(find.text(t('common.try_again')));
    await tester.pumpAndSettle();
    expect(find.text(t('common.try_again')), findsNothing);
    expect(byKey('invoices-add'), findsNothing);
  });

  testWidgets('without a connection the last answer is shown as one, and it keeps no secrets', (tester) async {
    final app = InvoicesHarness();
    await app.openInvoiceList(tester, small: false);
    expect(app.kept, contains('INV-0012'));
    for (final secret in [secretEmail, secretBank]) {
      expect(app.kept, isNot(contains(secret)));
    }
    final later = InvoicesHarness();
    later.prefs.values.addAll(app.prefs.values);
    later.api.on('GET /invoices', (_) => throw http.ClientException('no connection'));
    await tester.pumpWidget(const SizedBox());
    await later.openInvoiceList(tester, small: false);
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(_shown(), hasLength(5));
  });

  testWidgets('a refusal is not overwritten by what the phone kept', (tester) async {
    final app = InvoicesHarness();
    await app.openInvoiceList(tester, small: false);
    app.api.on('GET /invoices', (_) => FakeApi.error(403, 'forbidden', 'No.'));
    app.container.read(invoicesChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(_shown(), isEmpty);
    app.api.on('GET /invoices', (_) => throw http.ClientException('no connection'));
    app.container.read(invoicesChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(_shown(), isEmpty);
    expect(app.kept, isNot(contains('INV-0012')));
  });

  testWidgets('an answer for the workspace before is never shown in the next', (tester) async {
    final app = InvoicesHarness();
    final late = Completer<http.Response>();
    final answered = app.api;
    await app.openInvoiceList(tester, small: false);
    await search(tester, 'invoices-search', 'INV-0012');
    answered.on(
      'GET /invoices',
      (request) => request.headers['X-Workspace-Id'] == '01WSHOME'
          ? late.future
          : FakeApi.jsonResponse({
              'data': <Object>[],
              'meta': {'next_cursor': null},
            }),
    );
    app.container.read(invoicesChangesProvider.notifier).reload();
    await tester.pump();
    app.switchWorkspace('01WSSHOP');
    await tester.pump();
    late.complete(
      FakeApi.jsonResponse({
        'data': [invoiceJson('i1', number: 'INV-0012')],
        'meta': {'next_cursor': null},
      }),
    );
    await tester.pumpAndSettle();
    expect(find.textContaining('INV-0012', findRichText: true), findsNothing);
    // What was searched for in one workspace is not asked in the other.
    final asked = answered.sent('GET /invoices').where((r) => r.headers['X-Workspace-Id'] == '01WSSHOP');
    expect(asked, isNotEmpty);
    expect(asked.where((r) => r.url.queryParameters.containsKey('filter[search]')), isEmpty);
  });

  testWidgets('hidden amounts are hidden, also in what an invoice has left', (tester) async {
    final app = InvoicesHarness()..hideBalances();
    app.invoices = [
      invoiceJson('i2', number: 'INV-0011', status: 'partial', payments: [paymentJson('p1', 123400)]),
    ];
    await app.openInvoiceList(tester);
    for (final part in ['5,000', '3,766']) {
      expect(find.textContaining(part, findRichText: true), findsNothing);
    }
  });

  testWidgets('the home page shows who owes, and leads to it', (tester) async {
    final app = InvoicesHarness()..withWidget = true;
    await app.pump(tester, small: true);
    await scrollTo(tester, byKey('invoices-unpaid'));
    expect(inside('unpaid-open', '7,000'), findsOneWidget);
    expect(inside('unpaid-late', '2,000'), findsOneWidget);
    // What is left, not the total.
    expect(inside('unpaid-i2', '2,000'), findsOneWidget);
    await tapKey(tester, 'unpaid-i1');
    expect(byKey('invoice-hero'), findsOneWidget);
  });

  testWidgets('the home page says when nobody owes, and keeps quiet when the API has nothing to say', (tester) async {
    final app = InvoicesHarness()
      ..withWidget = true
      ..invoices = [];
    await app.pump(tester);
    await scrollTo(tester, find.text(t('invoices.widget.empty')));
    app.api.json('GET /dashboard', {
      'widgets': [
        {'key': 'invoices_unpaid', 'data': null},
      ],
    });
    app.container.read(invoicesChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('invoices.widget.empty')), findsNothing);
    expect(byKey('invoices-unpaid'), findsNothing);
  });

  testWidgets('without the module nothing of it is there', (tester) async {
    final app = InvoicesHarness()..api.json('GET /me/capabilities', capabilitiesJson());
    await app.pump(tester);
    expect(byKey('nav-invoices'), findsNothing);
    expect(app.api.sent('GET /invoices'), isEmpty);
  });
}
