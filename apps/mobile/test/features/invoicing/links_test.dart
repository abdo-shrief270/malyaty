import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/invoicing/invoicing_feature.dart';
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';

import '../contacts/support.dart' show dueJson;
import 'support.dart';

void main() {
  group('a project', () {
    Future<InvoicesHarness> open(WidgetTester tester, {InvoicesHarness? app}) async {
      final harness = app ?? InvoicesHarness();
      await harness.start(tester, (context) => openProject(context, 'site'));
      return harness;
    }

    testWidgets('shows its invoices, and each opens', (tester) async {
      final app = await open(tester);
      await scrollTo(tester, byKey('project-invoices'));
      expect(app.api.sent('GET /invoices').last.url.queryParameters['filter[project_id]'], 'site');
      expect(byKey('project-invoice-i3'), findsOneWidget);
      expect(byKey('project-invoice-i1'), findsNothing);
      await tapKey(tester, 'project-invoice-i3');
      expect(byKey('invoice-edit'), findsOneWidget);
    });

    testWidgets('puts a stage on a new invoice', (tester) async {
      final app = await open(tester);
      await tapKey(tester, 'stage-bill-s1');
      expect(inside('line-0', 'التصميم'), findsOneWidget);
      await tapKey(tester, 'form-save');
      final body = app.api.lastBody('POST /invoices');
      expect(body['project_id'], 'site');
      expect((body['items'] as List).single, {
        'description': 'التصميم',
        'quantity': '1',
        'unit_amount': money(400000),
        'milestone_id': 's1',
      });
      // It is there among the invoices of the project.
      expect(byKey('project-invoice-new1'), findsOneWidget);
    });

    testWidgets('leads to the invoice a stage is on', (tester) async {
      await open(tester);
      await tapKey(tester, 'stage-invoice-s3');
      expect(inside('invoice-hero', '5,000'), findsOneWidget);
    });

    testWidgets('whoever may only look sees them and writes none', (tester) async {
      await open(tester, app: InvoicesHarness(permissions: seeingRights));
      await scrollTo(tester, byKey('project-invoices'));
      expect(find.text(t('invoices.add')), findsNothing);
      expect(byKey('stage-bill-s1'), findsNothing);
      expect(byKey('project-invoice'), findsNothing);
    });

    testWidgets('without the module nothing of it is there', (tester) async {
      final app = await open(
        tester,
        app: InvoicesHarness(permissions: [...workRights.where((right) => !right.startsWith('invoicing.'))]),
      );
      expect(byKey('project-stages'), findsOneWidget);
      expect(byKey('project-invoices'), findsNothing);
      expect(byKey('stage-invoice-s3'), findsNothing);
      expect(byKey('project-invoice'), findsNothing);
      expect(app.api.sent('GET /invoices'), isEmpty);
    });

    testWidgets('says that they did not load, and the rest of it stays', (tester) async {
      final app = InvoicesHarness()..api.fails('GET /invoices', 500, 'server_error');
      await open(tester, app: app);
      await scrollTo(tester, byKey('project-invoices'));
      expect(
        find.descendant(of: byKey('project-invoices'), matching: find.text(t('common.try_again'))),
        findsOneWidget,
      );
      expect(byKey('project-stages'), findsOneWidget);
    });
  });

  testWidgets('what a client owes leads to the invoice that asks for it', (tester) async {
    final due = {
      ...dueJson('d1', contact: 'nour', name: 'شركة النور', kind: 'invoice', origin: 'invoice', payments: const []),
      'origin': {'type': 'invoice', 'id': 'i1'},
    };
    final app = InvoicesHarness()..api.json('GET /dues/d1', {'data': due});
    await app.start(tester, (context) => openDue(context, 'd1'));
    await scrollTo(tester, byKey('due-origin'));
    await tapVisible(tester, find.text(t('invoices.open')));
    expect(byKey('invoice-pay'), findsOneWidget);
  });

  testWidgets('the quick action starts a new one', (tester) async {
    final app = InvoicesHarness();
    await app.pump(tester);
    await tapKey(tester, 'quick-action-invoice.create');
    expect(byKey('form-client'), findsOneWidget);
  });

  testWidgets('a write somewhere else is seen on the list and on one invoice', (tester) async {
    final app = InvoicesHarness();
    await app.start(tester, (context) => openInvoice(context, 'i1'));
    // The payment of another invoice was cancelled among the transactions, a contact got another name.
    for (final tell in [
      () => app.container.read(transactionChangesProvider.notifier).reload(),
      () => app.container.read(contactsChangesProvider.notifier).reload(),
      () => app.container.read(projectChangesProvider.notifier).reload(),
      () => app.container.read(invoicesChangesProvider.notifier).reload(),
    ]) {
      final before = app.api.sent('GET /invoices/i1').length;
      tell();
      await tester.pumpAndSettle();
      expect(app.api.sent('GET /invoices/i1').length, before + 1);
    }
  });
}
