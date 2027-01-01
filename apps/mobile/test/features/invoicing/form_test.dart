import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/invoicing/presentation/invoice_form_screen.dart';
import 'package:malyaty/features/invoicing/presentation/invoicing_providers.dart' show invoiceLoaderProvider;
import 'package:malyaty/features/projects/projects_feature.dart' show Project;

import 'support.dart';

const create = 'POST /invoices';
const change = 'PATCH /invoices/i3';

void main() {
  Future<InvoicesHarness> openNew(WidgetTester tester, {InvoicesHarness? app, bool small = true}) async {
    final harness = app ?? InvoicesHarness();
    await harness.start(tester, writeInvoice, small: small);
    return harness;
  }

  /// A new one for the site: design 4,000.00, coding 6,000.00 and three and a half hours.
  Future<InvoicesHarness> openForSite(
    WidgetTester tester, {
    InvoicesHarness? app,
    List<String> stages = const [],
    bool withTime = false,
    bool small = true,
  }) async {
    final harness = app ?? InvoicesHarness();
    final project = Project.fromJson(harness.projects.first);
    await harness.start(
      tester,
      (context) => writeInvoice(context, project: project, milestoneIds: stages, withTime: withTime),
      small: small,
    );
    return harness;
  }

  Future<InvoicesHarness> openDraft(WidgetTester tester, {InvoicesHarness? app, bool small = true}) async {
    final harness = app ?? InvoicesHarness();
    await harness.openInvoiceList(tester, small: small);
    await tapKey(tester, 'invoice-i3');
    await tapKey(tester, 'invoice-edit');
    return harness;
  }

  Future<void> pickMona(WidgetTester tester) async {
    await tapKey(tester, 'form-client');
    await tapKey(tester, 'pick-contact-mona');
  }

  Future<void> addLine(WidgetTester tester, String what, String price, {String? quantity}) async {
    await tapKey(tester, 'add-line');
    await fill(tester, 'line-description', what);
    if (quantity != null) await fill(tester, 'line-quantity', quantity);
    await fill(tester, 'line-price', price);
    await tapKey(tester, 'line-done');
  }

  Map<String, dynamic> sent(InvoicesHarness app) => app.api.lastBody(create);

  group('a new invoice', () {
    testWidgets('by hand: what is typed is what is sent, and what nobody chose stays open', (tester) async {
      final app = await openNew(tester);
      await pickMona(tester);
      await addLine(tester, 'تصميم شعار\nثلاثة مقترحات', '1200.50', quantity: '2.5');
      expect(inside('form-total', '3,001.25'), findsOneWidget);
      await tapKey(tester, 'form-save');
      expect(sent(app), {
        'project_id': null,
        'contact_id': 'mona',
        'currency': 'EGP',
        // The API dates it on the day it is sent.
        'issued_on': null,
        'due_on': null,
        'language': 'ar',
        'notes': null,
        'discount': null,
        'items': [
          {'description': 'تصميم شعار\nثلاثة مقترحات', 'quantity': '2.50', 'unit_amount': money(120050)},
        ],
      });
      expect(find.text(t('invoices.saved')), findsOneWidget);
      expect(byKey('form-save'), findsNothing);
    });

    testWidgets('says what is missing instead of sending it', (tester) async {
      final app = await openNew(tester);
      await tapKey(tester, 'form-save');
      expect(find.text(t('invoices.form.missing.line')), findsOneWidget);
      expect(inside('form-client', t('invoices.form.missing.client')), findsWidgets);
      // A line that is not complete stays in its sheet.
      await tapKey(tester, 'add-line');
      await fill(tester, 'line-quantity', '0');
      await tapKey(tester, 'line-done');
      expect(find.text(t('invoices.form.missing.description')), findsOneWidget);
      expect(find.text(t('invoices.form.missing.quantity')), findsOneWidget);
      expect(find.text(t('invoices.form.missing.price')), findsOneWidget);
      expect(app.api.sent(create), isEmpty);
    });

    testWidgets('a client can be added on the way', (tester) async {
      await openNew(tester);
      await tapKey(tester, 'form-client');
      expect(byKey('contact-picker-add'), findsOneWidget);
    });

    testWidgets('its day, language, currency, discount and note are behind "More details"', (tester) async {
      final app = await openNew(tester);
      await pickMona(tester);
      await addLine(tester, 'شعار', '1000');
      expect(byKey('form-discount'), findsNothing);
      await tapKey(tester, 'form-more');
      await tapKey(tester, 'language-en');
      await fill(tester, 'form-discount', '2000');
      await fill(tester, 'form-notes', 'Thank you');
      await tapKey(tester, 'form-save');
      expect(find.text(t('invoices.form.missing.discount')), findsOneWidget);
      expect(app.api.sent(create), isEmpty);
      await fill(tester, 'form-discount', '250');
      expect(inside('form-total', '750'), findsOneWidget);
      await tapKey(tester, 'form-save');
      expect(sent(app)['language'], 'en');
      expect(sent(app)['discount'], money(25000));
      expect(sent(app)['notes'], 'Thank you');
      expect(sent(app)['issued_on'], isNull);
    });

    testWidgets('one with nothing to pay can be kept and not sent', (tester) async {
      final app = await openNew(tester);
      await pickMona(tester);
      await addLine(tester, 'هدية', '0');
      await tapKey(tester, 'form-send');
      expect(find.text(t('invoices.form.missing.zero')), findsOneWidget);
      expect(app.api.sent(create), isEmpty);
      await tapKey(tester, 'form-save');
      expect(app.madeInvoices, 1);
    });

    testWidgets('goes on to sending, and the draft is there when nobody sends it', (tester) async {
      final app = await openNew(tester);
      await pickMona(tester);
      await addLine(tester, 'شعار', '1000');
      await tapKey(tester, 'form-send');
      expect(app.madeInvoices, 1);
      expect(byKey('send-what-happens'), findsOneWidget);
      await goBack(tester);
      expect(byKey('invoice-edit'), findsOneWidget);
    });

    testWidgets('a line can be changed and removed', (tester) async {
      await openNew(tester);
      await addLine(tester, 'شعار', '1000');
      await addLine(tester, 'بطاقات', '300');
      await tapKey(tester, 'line-0');
      await fill(tester, 'line-price', '1100');
      await tapKey(tester, 'line-done');
      expect(inside('form-total', '1,400'), findsOneWidget);
      await tapKey(tester, 'line-1');
      await tapKey(tester, 'line-remove');
      expect(byKey('line-1'), findsNothing);
      expect(inside('form-total', '1,100'), findsOneWidget);
    });

    testWidgets('shows it as the client gets it, before it is saved', (tester) async {
      final app = await openNew(tester, app: InvoicesHarness(language: 'en'));
      await pickMona(tester);
      await addLine(tester, 'شعار', '1000');
      await tapKey(tester, 'form-look');
      expect(inside('invoice-sheet', 'منى السيد'), findsWidgets);
      expect(inside('invoice-sheet', 'سارة عادل للتصميم'), findsWidgets);
      expect(inside('invoice-sheet', t('invoices.sheet.to_pay')), findsOneWidget);
      expect(app.api.sent(create), isEmpty);
    });

    testWidgets('asks before what was typed is lost, on the page and in a line', (tester) async {
      await openNew(tester);
      await tapKey(tester, 'add-line');
      await fill(tester, 'line-description', 'شعار');
      await tester.binding.handlePopRoute();
      await tester.pumpAndSettle();
      expect(find.text(t('leave.title')), findsOneWidget);
      await tester.tap(find.text(t('leave.stay')));
      await tester.pumpAndSettle();
      await fill(tester, 'line-price', '10');
      await tapKey(tester, 'line-done');
      await goBack(tester);
      expect(find.text(t('leave.title')), findsOneWidget);
    });

    testWidgets('without what the settings say it does not start, and says so', (tester) async {
      final app = InvoicesHarness()..api.fails('GET /invoice-settings', 500, 'server_error');
      await openNew(tester, app: app);
      expect(byKey('form-client'), findsNothing);
      expect(find.text(t('common.try_again')), findsOneWidget);
      app.api.json('GET /invoice-settings', {'data': app.settings});
      await tester.tap(find.text(t('common.try_again')));
      await tester.pumpAndSettle();
      expect(byKey('form-client'), findsOneWidget);
    });
  });

  group('the work of a project', () {
    testWidgets('names its client and currency, and offers its hours in one tap', (tester) async {
      final app = await openNew(tester);
      await tapKey(tester, 'form-project');
      await tapKey(tester, 'pick-project-site');
      expect(inside('form-client', 'شركة النور'), findsWidgets);
      // 210 minutes at 400.00
      await scrollTo(tester, byKey('form-ready'));
      expect(inside('form-ready', '1,400'), findsOneWidget);
      await tapKey(tester, 'add-ready');
      expect(byKey('form-ready'), findsNothing);
      expect(inside('form-total', '1,400'), findsOneWidget);
      await tapKey(tester, 'form-save');
      expect(sent(app)['project_id'], 'site');
      final item = (sent(app)['items'] as List).single as Map;
      expect(item['time_entry_ids'], ['t1', 't2', 't3']);
      expect(item['unit_amount'], money(40000));
      expect(item.containsKey('quantity'), isFalse);
    });

    testWidgets('only the hours that are chosen', (tester) async {
      final app = await openForSite(tester);
      await tapKey(tester, 'add-hours');
      await scrollTo(tester, byKey('hours-t3'));
      expect(inside('hours-t3', 'خلود'), findsOneWidget);
      await tapKey(tester, 'hours-t2');
      await tapKey(tester, 'hours-add');
      await tapKey(tester, 'form-save');
      expect(((sent(app)['items'] as List).single as Map)['time_entry_ids'], ['t1', 't3']);
    });

    testWidgets('a stage that can still be asked for', (tester) async {
      final app = await openForSite(tester);
      await tapKey(tester, 'add-stage');
      expect(byKey('stage-s1'), findsOneWidget);
      // One is on another invoice, and a part of the other is paid.
      expect(byKey('stage-s3'), findsNothing);
      expect(byKey('stage-s4'), findsNothing);
      await tapKey(tester, 'stage-s1');
      await tapKey(tester, 'add-stage');
      expect(byKey('stage-s1'), findsNothing);
      await tapKey(tester, 'stage-s2');
      await tapKey(tester, 'form-save');
      expect([for (final item in sent(app)['items'] as List) (item as Map)['milestone_id']], ['s1', 's2']);
    });

    testWidgets('what the project opened it with is on it, and nobody has to save that', (tester) async {
      await openForSite(tester, stages: ['s1'], withTime: true);
      expect(inside('line-0', 'التصميم'), findsOneWidget);
      expect(inside('line-1', '3.50 × 400'), findsOneWidget);
      expect(inside('form-total', '5,400'), findsOneWidget);
      await goBack(tester);
      expect(find.text(t('leave.title')), findsNothing);
      expect(byKey('form-save'), findsNothing);
    });

    testWidgets('hours without an agreed price ask for one', (tester) async {
      final app = InvoicesHarness();
      app.projects = [projectJson('site', 'موقع شركة النور', rate: null), ...app.projects.skip(1)];
      await openForSite(tester, app: app);
      await tapKey(tester, 'add-ready');
      expect(byKey('line-price'), findsOneWidget);
      expect(byKey('line-quantity'), findsNothing);
      await fill(tester, 'line-price', '100');
      await tapKey(tester, 'line-done');
      expect(inside('form-total', '350'), findsOneWidget);
    });

    testWidgets('another project or client takes the lines of this one off, and says so', (tester) async {
      await openForSite(tester, stages: ['s1']);
      await addLine(tester, 'شعار', '1000');
      await tapKey(tester, 'form-project');
      await tapKey(tester, 'pick-project-shop');
      expect(byKey('taken-off'), findsOneWidget);
      expect(inside('line-0', 'شعار'), findsOneWidget);
      expect(byKey('line-1'), findsNothing);
      expect(inside('form-client', 'منى السيد'), findsWidgets);
    });

    testWidgets('that went on another invoice meanwhile is marked on its line', (tester) async {
      final app = await openForSite(tester, stages: ['s1'], withTime: true);
      app
        ..projects = [
          projectJson(
            'site',
            'موقع شركة النور',
            stages: [
              stageJson('s1', 'التصميم', 400000, status: 'invoiced', invoice: {'id': 'i9', 'status': 'draft'}),
            ],
          ),
        ]
        ..api.fails(create, 409, 'work_already_invoiced');
      await tapKey(tester, 'form-save');
      expect(find.text(t('invoices.error.work_already_invoiced')), findsOneWidget);
      await scrollTo(tester, byKey('line-0'));
      expect(inside('line-0', t('invoices.form.taken.stage')), findsOneWidget);
      expect(inside('line-1', t('invoices.form.taken.hours')), findsNothing);
    });

    testWidgets('a member who may not change the project gets its hours and no stages', (tester) async {
      final app = InvoicesHarness(permissions: [...workRights.where((right) => right != 'projects.update')]);
      await openForSite(tester, app: app, stages: ['s1']);
      expect(byKey('add-stage'), findsNothing);
      expect(byKey('add-hours'), findsOneWidget);
      expect(byKey('line-0'), findsNothing);
    });

    testWidgets('that did not load is said, and the invoice can be written by hand', (tester) async {
      final app = InvoicesHarness()..api.fails('GET /projects/site', 500, 'server_error');
      await openForSite(tester, app: app);
      expect(byKey('work-failed'), findsOneWidget);
      await addLine(tester, 'شعار', '1000');
      await tapKey(tester, 'form-save');
      expect(app.madeInvoices, 1);
    });

    testWidgets('that did not load does not keep what is written by hand from being saved', (tester) async {
      final app = InvoicesHarness();
      final answer = Completer<http.Response>();
      app.api.on('GET /projects/site', (_) => answer.future);
      await openForSite(tester, app: app, stages: ['s1'], withTime: true);
      await addLine(tester, 'شعار', '1000');
      // While it is on its way, nothing is saved without it.
      await tapKey(tester, 'form-save');
      expect(app.api.sent(create), isEmpty);
      answer.complete(FakeApi.error(500, 'server_error', 'No.'));
      await tester.pumpAndSettle();
      expect(byKey('work-failed'), findsOneWidget);
      await tapKey(tester, 'form-save');
      expect(app.madeInvoices, 1);
    });

    testWidgets('a discount the new currency has no decimals for stays, and says what is wrong', (tester) async {
      final app = InvoicesHarness();
      app.projects = [
        app.projects.first,
        projectJson('shop', 'متجر منى', client: (id: 'mona', name: 'منى السيد'), currency: 'JPY'),
      ];
      await openNew(tester, app: app);
      await addLine(tester, 'شعار', '1000');
      await tapKey(tester, 'form-more');
      await fill(tester, 'form-discount', '12.50');
      await tapKey(tester, 'form-more');
      expect(byKey('form-discount'), findsNothing);
      await tapKey(tester, 'form-project');
      await tapKey(tester, 'pick-project-shop');
      await scrollTo(tester, byKey('form-discount'));
      expect(inside('form-discount', '12.50'), findsOneWidget);
      expect(find.text(t('amount.no_decimals', params: {'currency': 'JPY'})), findsOneWidget);
      // It cannot be folded away as long as it is wrong.
      await tapKey(tester, 'form-more');
      await tapKey(tester, 'form-save');
      expect(app.api.sent(create), isEmpty);
      await fill(tester, 'form-discount', '12');
      await tapKey(tester, 'form-save');
      expect(sent(app)['discount'], money(12, 'JPY'));
    });

    testWidgets('without projects and time there is only what is typed', (tester) async {
      final app = InvoicesHarness(permissions: [...invoiceRights, 'contacts.view']);
      await openNew(tester, app: app);
      expect(byKey('form-project'), findsNothing);
      expect(byKey('add-stage'), findsNothing);
      expect(byKey('add-hours'), findsNothing);
      expect(byKey('add-line'), findsOneWidget);
      expect(app.api.requests.where((r) => r.url.path.contains('projects') || r.url.path.contains('time')), isEmpty);
    });
  });

  group('an answer that is lost', () {
    Future<InvoicesHarness> fillIn(WidgetTester tester) async {
      final app = await openNew(tester);
      await pickMona(tester);
      await addLine(tester, 'شعار', '1000');
      return app;
    }

    testWidgets('is said, and trying again makes no second invoice', (tester) async {
      final app = await fillIn(tester);
      late http.Response made;
      final api = app.api;
      app.losesAnswer(create, (request) => made = app.make(request));
      await tapKey(tester, 'form-save');
      expect(made.statusCode, 201);
      expect(byKey('unsure-look'), findsOneWidget);
      expect(byKey('unsure-again'), findsNothing);
      api.on(create, app.make);
      await tapKey(tester, 'form-save');
      expect(app.keysOf(create).toSet(), hasLength(1));
      expect(app.madeInvoices, 1);
      expect(byKey('form-save'), findsNothing);
    });

    testWidgets('leads to the drafts, and comes back to what was typed', (tester) async {
      final app = await fillIn(tester);
      app.losesAnswer(create, null);
      await tapKey(tester, 'form-save');
      await tapKey(tester, 'unsure-look');
      expect(byKey('invoice-i3'), findsOneWidget);
      expect(byKey('invoice-i1'), findsNothing);
      await goBack(tester);
      expect(inside('form-total', '1,000'), findsOneWidget);
    });

    testWidgets('after the API gave up it is made anew only when somebody says so', (tester) async {
      final app = await fillIn(tester);
      app.api.fails(create, 500, 'server_error');
      await tapKey(tester, 'form-save');
      app.api.on(create, app.make);
      await tapKey(tester, 'unsure-again');
      expect(app.keysOf(create).toSet(), hasLength(2));
      expect(app.madeInvoices, 1);
    });

    testWidgets('of a change is found out by asking', (tester) async {
      final app = await openDraft(tester);
      await addLine(tester, 'شعار', '1000');
      app.losesAnswer(change, (request) => app.save('i3', request));
      await tapKey(tester, 'form-save');
      expect(byKey('form-save'), findsNothing);
      expect(inside('invoice-hero', '1,800'), findsOneWidget);
    });

    testWidgets('of a change that never got there says so', (tester) async {
      final app = await openDraft(tester);
      await addLine(tester, 'شعار', '1000');
      app.losesAnswer(change, null);
      await tapKey(tester, 'form-save');
      expect(byKey('form-error'), findsOneWidget);
      expect(inside('form-total', '1,800'), findsOneWidget);
    });

    testWidgets('in another workspace says nothing there', (tester) async {
      final app = await fillIn(tester);
      final answer = Completer<http.Response>();
      late http.Request asked;
      app.api.on(create, (request) {
        asked = request;
        return answer.future;
      });
      await tester.tap(byKey('form-save'));
      await tester.pump();
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      answer.complete(app.make(asked));
      await tester.pumpAndSettle();
      expect(byKey('form-save'), findsNothing);
      expect(find.text(t('invoices.saved')), findsNothing);
    });
  });

  group('a draft', () {
    testWidgets('sends only what is different', (tester) async {
      final app = await openDraft(tester);
      await tapKey(tester, 'form-more');
      await fill(tester, 'form-notes', 'شكرًا لك');
      await tapKey(tester, 'form-save');
      expect(app.api.lastBody(change), {'notes': 'شكرًا لك'});
      // The invoice behind it is up to date.
      await scrollTo(tester, byKey('invoice-sheet'));
      expect(inside('invoice-sheet', 'شكرًا لك'), findsOneWidget);
    });

    testWidgets('that somebody else changed meanwhile keeps both, and sends only what was typed here', (tester) async {
      final app = await openDraft(tester);
      await tapKey(tester, 'form-more');
      await fill(tester, 'form-notes', 'شكرًا لك');
      app.put(
        invoiceJson(
          'i3',
          status: 'draft',
          project: InvoicesHarness.site,
          items: [itemJson('صيانة', 80000), itemJson('استضافة', 20000)],
          discount: 5000,
          dueOn: '2027-02-01',
          language: 'en',
        ),
      );
      app.container.invalidate(invoiceLoaderProvider('i3'));
      await tester.pumpAndSettle();
      // What nobody typed in follows.
      expect(inside('form-total', '950'), findsOneWidget);
      expect(inside('line-1', 'استضافة'), findsOneWidget);
      await scrollTo(tester, byKey('form-discount'));
      expect(inside('form-discount', '50'), findsOneWidget);
      await tapKey(tester, 'form-save');
      expect(app.api.lastBody(change), {'notes': 'شكرًا لك'});
    });

    testWidgets('that somebody else changed is not put back after a refusal', (tester) async {
      final app = await openDraft(tester);
      await tapKey(tester, 'form-more');
      await fill(tester, 'form-notes', 'شكرًا لك');
      app.put(invoiceJson('i3', status: 'draft', project: InvoicesHarness.site, dueOn: '2027-02-01'));
      app.api.fails(change, 409, 'work_already_invoiced');
      await tapKey(tester, 'form-save');
      app.api.on(change, (request) => app.save('i3', request));
      await tapKey(tester, 'form-save');
      expect(app.api.lastBody(change), {'notes': 'شكرًا لك'});
      expect(app.invoiceOf('i3')!['due_on'], '2027-02-01');
    });

    testWidgets('that nobody changed is not sent at all', (tester) async {
      final app = await openDraft(tester);
      await tapKey(tester, 'form-save');
      expect(app.api.sent(change), isEmpty);
      expect(byKey('form-save'), findsNothing);
    });

    testWidgets('that got its number meanwhile closes and says why', (tester) async {
      final app = await openDraft(tester);
      await addLine(tester, 'شعار', '1000');
      app.put(invoiceJson('i3', number: 'INV-0013'));
      app.api.fails(change, 409, 'invoice_not_draft');
      await tapKey(tester, 'form-save');
      expect(byKey('form-save'), findsNothing);
      expect(find.text(t('invoices.error.invoice_not_draft')), findsOneWidget);
      expect(byKey('invoice-pay'), findsOneWidget);
    });

    testWidgets('what the API says about a line stands at that line', (tester) async {
      final app = await openDraft(tester);
      await addLine(tester, 'شعار', '1000');
      app.api.fails(
        change,
        422,
        'validation_failed',
        details: {
          'fields': {
            'items.1.description': ['Not like this.'],
          },
        },
      );
      await tapKey(tester, 'form-save');
      await scrollTo(tester, byKey('line-1'));
      expect(inside('line-1', 'Not like this.'), findsOneWidget);
      await tapKey(tester, 'line-1');
      expect(find.text('Not like this.'), findsWidgets);
    });

    testWidgets('a day to pay before its own day is refused here', (tester) async {
      final app = InvoicesHarness()
        ..invoices = [invoiceJson('i3', status: 'draft', issuedOn: '2026-12-20', dueOn: '2026-12-15')];
      await openDraft(tester, app: app);
      await tapKey(tester, 'form-save');
      expect(app.api.sent(change), isEmpty);
      await scrollTo(tester, byKey('form-due'));
      expect(inside('form-due', t('invoices.form.missing.before')), findsWidgets);
    });
  });
}
