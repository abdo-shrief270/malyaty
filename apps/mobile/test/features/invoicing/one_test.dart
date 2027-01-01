import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/invoicing/invoicing_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

void main() {
  Future<InvoicesHarness> open(WidgetTester tester, String id, {InvoicesHarness? app, bool small = true}) async {
    final harness = app ?? InvoicesHarness();
    await harness.start(tester, (context) => openInvoice(context, id), small: small);
    return harness;
  }

  group('one invoice', () {
    testWidgets('tells what is left and until when, what was paid, and what happened', (tester) async {
      await open(tester, 'i2', app: InvoicesHarness(language: 'en'));
      String en(String key, [Map<String, Object?> params = const {}]) => t(key, language: 'en', params: params);
      expect(inside('invoice-hero', '2,000'), findsOneWidget);
      expect(
        inside('invoice-hero', en('invoices.one.was_due.other', {'date': 'Dec 19, 2026', 'count': 3})),
        findsOneWidget,
      );
      expect(inside('invoice-hero', '3,000'), findsOneWidget);
      await scrollTo(tester, byKey('payment-p1'));
      expect(inside('payment-p1', '1,000'), findsOneWidget);
      await scrollTo(tester, byKey('happened-emailed'));
      expect(inside('happened-emailed', secretEmail), findsOneWidget);
      expect(inside('happened-made', en('invoices.one.happened.by_you')), findsOneWidget);
      // Something of it is paid: it says what to do first instead of cancelling.
      await tapKey(tester, 'invoice-cancel');
      expect(find.text(en('invoices.one.cancel.refused')), findsOneWidget);
      expect(byKey('refused-payments'), findsOneWidget);
    });

    testWidgets('shows the invoice in its own language and direction, whatever the app is in', (tester) async {
      final app = InvoicesHarness()
        ..invoices = [invoiceJson('i1', number: 'INV-0012', language: 'en', discount: 50000, notes: 'Thank you')];
      await open(tester, 'i1', app: app, small: false);
      await scrollTo(tester, byKey('invoice-sheet'));
      expect(inside('invoice-sheet', t('invoices.sheet.to_pay', language: 'en')), findsOneWidget);
      expect(inside('invoice-sheet', 'December 31, 2026'), findsOneWidget);
      expect(inside('invoice-sheet', secretBank), findsOneWidget);
      // A phone number keeps its own direction in an Arabic invoice too.
      expect(inside('invoice-sheet', '\u2068+20 100 555 0101\u2069'), findsOneWidget);
      expect(inside('invoice-sheet-total', '4,500'), findsOneWidget);
    });

    testWidgets('one that is paid can be neither paid nor cancelled', (tester) async {
      await open(tester, 'i4');
      expect(byKey('invoice-pay'), findsNothing);
      expect(byKey('invoice-send'), findsOneWidget);
      expect(byKey('invoice-edit'), findsNothing);
    });

    testWidgets('a viewer gets the PDF and nothing that changes it', (tester) async {
      final app = await open(tester, 'i1', app: InvoicesHarness(permissions: seeingRights));
      for (final key in ['invoice-pay', 'invoice-send', 'invoice-cancel', 'invoice-edit']) {
        expect(byKey(key), findsNothing, reason: key);
      }
      await tapKey(tester, 'invoice-pdf');
      expect(app.opener.opened.single, (name: 'INV-0012.pdf', mime: 'application/pdf', size: 11));
    });

    testWidgets('is cancelled after a question, and what the client owes is asked for again', (tester) async {
      final app = await open(tester, 'i1');
      await tapKey(tester, 'invoice-cancel');
      await tester.tap(find.text(t('invoices.one.cancel.keep')));
      await tester.pumpAndSettle();
      expect(app.api.sent('POST /invoices/i1/void'), isEmpty);
      await tapKey(tester, 'invoice-cancel');
      await tester.tap(find.text(t('invoices.one.cancel.action')).last);
      await tester.pumpAndSettle();
      expect(app.invoiceOf('i1')!['status'], 'void');
      expect(inside('invoice-hero', '5,000'), findsOneWidget);
      expect(byKey('invoice-pay'), findsNothing);
    });

    testWidgets('that somebody just paid is not cancelled, and leads to the payment', (tester) async {
      final app = await open(tester, 'i1');
      app.api.on('POST /invoices/i1/void', (_) {
        app.put(invoiceJson('i1', number: 'INV-0012', status: 'partial', payments: [paymentJson('p9', 1000)]));
        return FakeApi.error(409, 'due_has_payments', 'Paid.');
      });
      await tapKey(tester, 'invoice-cancel');
      await tester.tap(find.text(t('invoices.one.cancel.action')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('invoices.one.cancel.refused')), findsOneWidget);
      expect(byKey('refused-payments'), findsOneWidget);
    });

    testWidgets('a cancel whose answer is lost says that it is done when it is', (tester) async {
      final app = await open(tester, 'i1');
      app.losesAnswer('POST /invoices/i1/void', (_) {
        app.put(invoiceJson('i1', number: 'INV-0012', status: 'void'));
        return app.answer('i1');
      });
      await tapKey(tester, 'invoice-cancel');
      await tester.tap(find.text(t('invoices.one.cancel.action')).last);
      await tester.pumpAndSettle();
      expect(byKey('form-error'), findsNothing);
      expect(find.textContaining('INV-0012'), findsWidgets);
      expect(byKey('invoice-pay'), findsNothing);
    });

    testWidgets('a cancel whose answer is lost says that nobody knows while nobody does', (tester) async {
      final app = await open(tester, 'i1');
      app.losesAnswer('POST /invoices/i1/void', null);
      await tapKey(tester, 'invoice-cancel');
      await tester.tap(find.text(t('invoices.one.cancel.action')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('invoices.lost.change')), findsOneWidget);
    });

    testWidgets('a draft is deleted after a question, and its page closes', (tester) async {
      final app = InvoicesHarness();
      await app.openInvoiceList(tester);
      await tapKey(tester, 'invoice-i3');
      await tapKey(tester, 'invoice-delete');
      await tester.tap(find.text(t('invoices.one.delete.action')).last);
      await tester.pumpAndSettle();
      expect(app.invoiceOf('i3'), isNull);
      expect(byKey('invoice-hero'), findsNothing);
      expect(byKey('invoice-i3'), findsNothing);
    });

    for (final (status, code, says) in [
      (200, '', 'invoices.one.cancel.done'),
      (409, 'invoice_is_void', 'leave.not_saved'),
      (502, 'bad_gateway', 'invoices.lost.change'),
    ]) {
      testWidgets('cancelling that is answered with $status after the page was left says how it went', (tester) async {
        final app = await open(tester, 'i1');
        final answer = Completer<http.Response>();
        app.api.on('POST /invoices/i1/void', (_) => answer.future);
        await scrollTo(tester, byKey('invoice-cancel'));
        await tester.tap(byKey('invoice-cancel'));
        await tester.pumpAndSettle();
        await tester.tap(find.text(t('invoices.one.cancel.action')).last);
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 500));
        tester.state<NavigatorState>(find.byType(Navigator).first).pop();
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 500));
        expect(byKey('invoice-hero'), findsNothing);
        answer.complete(status == 200 ? app.answer('i1') : FakeApi.error(status, code, 'No.'));
        await tester.pumpAndSettle();
        final words = t(
          says,
          params: {'number': '\u2068INV-0012\u2069', 'reason': t('invoices.error.invoice_is_void')},
        );
        expect(find.text(words), findsOneWidget);
      });
    }

    testWidgets('who cannot change a payment is not led to them', (tester) async {
      await open(tester, 'i2', app: InvoicesHarness(permissions: seeingRights));
      await scrollTo(tester, byKey('invoice-payments'));
      expect(byKey('payment-p1'), findsOneWidget);
      expect(find.text(t('invoices.one.payments.change')), findsNothing);
    });

    testWidgets('who can is', (tester) async {
      await open(tester, 'i2');
      await scrollTo(tester, byKey('invoice-payments'));
      expect(find.text(t('invoices.one.payments.change')), findsOneWidget);
    });

    testWidgets('one that is gone says so, and the list drops it', (tester) async {
      final app = InvoicesHarness();
      await app.openInvoiceList(tester, small: false);
      app.invoices = [...app.invoices.where((one) => one['id'] != 'i1')];
      await tapKey(tester, 'invoice-i1');
      expect(find.text(t('invoices.gone')), findsOneWidget);
      await goBack(tester);
      expect(byKey('invoice-i1'), findsNothing);
    });

    testWidgets('a draft with a stage says why the member cannot send it', (tester) async {
      final app = InvoicesHarness()
        ..invoices = [
          invoiceJson(
            'i3',
            status: 'draft',
            items: [itemJson('التصميم', 100, stage: 's1')],
            canStage: false,
          ),
        ];
      await open(tester, 'i3', app: app);
      expect(byKey('invoice-held'), findsOneWidget);
      expect(byKey('invoice-send'), findsNothing);
      expect(byKey('invoice-edit'), findsOneWidget);
    });

    testWidgets('leads to its project', (tester) async {
      await open(tester, 'i3');
      await tapKey(tester, 'invoice-project');
      await scrollTo(tester, byKey('project-invoices'));
      expect(byKey('project-invoice-i3'), findsOneWidget);
    });

    testWidgets('closes when the workspace changes', (tester) async {
      final app = await open(tester, 'i1');
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('invoice-hero'), findsNothing);
      expect(app.api.sent('GET /invoices/i1').where((r) => r.headers['X-Workspace-Id'] == '01WSSHOP'), isEmpty);
    });
  });

  group('the PDF', () {
    testWidgets('says when no app of the phone opens it, and when it did not come', (tester) async {
      final app = await open(tester, 'i1');
      app.opener.finds = false;
      await tapKey(tester, 'invoice-pdf');
      expect(find.text(t('attachments.no_app')), findsOneWidget);
      app.api.offline = true;
      await tapKey(tester, 'invoice-pdf');
      expect(app.opener.opened, isEmpty);
      expect(find.text(t('error.network')), findsOneWidget);
    });

    testWidgets('says why it does not open while the lock of the app is on', (tester) async {
      final app = await open(tester, 'i1', app: InvoicesHarness()..canOpen = false);
      await tapKey(tester, 'invoice-pdf');
      expect(find.text(t('invoices.pdf.no_open')), findsOneWidget);
      expect(app.api.sent('GET /invoices/i1/pdf'), isEmpty);
    });
  });

  group('sending', () {
    testWidgets('a draft says first what happens, and goes out with the usual message', (tester) async {
      final app = await open(tester, 'i3', small: false);
      await tapKey(tester, 'invoice-send');
      expect(byKey('send-what-happens'), findsOneWidget);
      expect(find.text(secretEmail), findsWidgets);
      await tapKey(tester, 'send-copy');
      await tapKey(tester, 'send-email');
      expect(app.api.lastBody('POST /invoices/i3/send'), {
        'to': secretEmail,
        'message': t('invoices.send.text', params: {'what': 'صيانة', 'name': 'Sara'}),
        'copy_me': false,
      });
      // Back on its page, with its number.
      expect(byKey('invoice-pay'), findsOneWidget);
      expect(find.textContaining('INV-0013'), findsWidgets);
      expect(app.api.sent('GET /dues'), isEmpty);
    });

    testWidgets('by hand it gets its number, and the PDF is offered at once', (tester) async {
      final app = await open(tester, 'i3');
      await tapKey(tester, 'invoice-send');
      await tapKey(tester, 'send-myself');
      expect(app.api.sent('POST /invoices/i3/issue'), hasLength(1));
      expect(byKey('invoice-ready'), findsOneWidget);
      await tapKey(tester, 'ready-pdf');
      expect(app.opener.opened.single.name, 'INV-0013.pdf');
      // Cancelled, it is not for sending any more.
      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('invoice-cancel'));
      await tapKey(tester, 'invoice-cancel');
      await tester.tap(find.text(t('invoices.one.cancel.action')).last);
      await tester.pumpAndSettle();
      expect(app.api.sent('POST /invoices/i3/void'), hasLength(1));
      expect(byKey('invoice-ready'), findsNothing);
    });

    testWidgets('the message is written in the direction of the invoice, not of the app', (tester) async {
      for (final (id, language, direction) in [('i3', 'en', TextDirection.ltr), ('i3', 'ar', TextDirection.rtl)]) {
        final app = InvoicesHarness(language: language == 'en' ? 'ar' : 'en')
          ..invoices = [invoiceJson(id, status: 'draft', language: language)];
        await open(tester, id, app: app);
        await tapKey(tester, 'invoice-send');
        await scrollTo(tester, byKey('send-message'));
        final field = find.descendant(of: byKey('send-message'), matching: find.byType(TextField));
        expect(tester.widget<TextField>(field).textDirection, direction);
        await tester.pumpWidget(const SizedBox.shrink());
      }
    });

    testWidgets('again: the one that is out opens as a PDF by hand, and gets no second number', (tester) async {
      final app = await open(tester, 'i1');
      await tapKey(tester, 'invoice-send');
      expect(byKey('send-what-happens'), findsNothing);
      await tapKey(tester, 'send-myself');
      expect(app.opener.opened, hasLength(1));
      expect(app.api.sent('POST /invoices/i1/issue'), isEmpty);
    });

    testWidgets('needs an address that is one', (tester) async {
      final app = await open(tester, 'i3');
      await tapKey(tester, 'invoice-send');
      await fill(tester, 'send-to', '');
      await tapKey(tester, 'send-email');
      expect(find.text(t('invoices.send.to_missing')), findsOneWidget);
      await fill(tester, 'send-to', 'nour');
      await tapKey(tester, 'send-email');
      expect(find.text(t('invoices.send.to_wrong')), findsOneWidget);
      expect(app.api.sent('POST /invoices/i3/send'), isEmpty);
    });

    testWidgets('says each refusal in its own words', (tester) async {
      final app = await open(tester, 'i3');
      await tapKey(tester, 'invoice-send');
      app.api.fails('POST /invoices/i3/send', 429, 'rate_limited');
      await tapKey(tester, 'send-email');
      expect(find.text(t('invoices.send.limit')), findsOneWidget);
      app.api.fails('POST /invoices/i3/send', 403, 'email_not_verified');
      app.api.noContent('POST /auth/email/resend');
      await tapKey(tester, 'send-email');
      await scrollTo(tester, byKey('confirm-email'));
      await tapKey(tester, 'confirm-resend');
      expect(byKey('confirm-sent'), findsOneWidget);
      app.api.fails(
        'POST /invoices/i3/send',
        422,
        'validation_failed',
        details: {
          'fields': {
            'to': ['Not this one.'],
          },
        },
      );
      await tapKey(tester, 'send-email');
      await scrollTo(tester, find.text('Not this one.'));
    });

    testWidgets('an address that is not confirmed is said before, until it is', (tester) async {
      final app = InvoicesHarness()
        ..api.json('GET /me', {
          'data': {
            'id': '01USER', 'name': 'Sara Adel', 'email': 'sara@example.com', 'locale': 'ar', //
            'email_verified': false,
          },
        });
      await open(tester, 'i3', app: app);
      await tapKey(tester, 'invoice-send');
      await scrollTo(tester, byKey('confirm-email'));
      app.api.json('GET /me', {
        'data': {
          'id': '01USER', 'name': 'Sara Adel', 'email': 'sara@example.com', 'locale': 'ar', //
          'email_verified': true,
        },
      });
      await background(tester);
      await foreground(tester);
      expect(byKey('confirm-email'), findsNothing);
    });

    testWidgets('without a way to be paid it leads to the details', (tester) async {
      final app = InvoicesHarness()..settings = settingsJson(pay: null);
      await open(tester, 'i3', app: app);
      await tapKey(tester, 'invoice-send');
      await scrollTo(tester, byKey('send-no-details'));
      await tester.tap(find.text(t('invoices.send.add_details')));
      await tester.pumpAndSettle();
      await fill(tester, 'details-payment_details', 'IBAN 1');
      await tapKey(tester, 'details-save');
      await goBack(tester);
      expect(byKey('send-no-details'), findsNothing);
      expect(byKey('send-to'), findsOneWidget);
    });

    testWidgets('that got no answer is found out, and never sent twice', (tester) async {
      final app = await open(tester, 'i3');
      await tapKey(tester, 'invoice-send');
      // It never got there: the same key goes again.
      app.losesAnswer('POST /invoices/i3/send', null);
      await tapKey(tester, 'send-email');
      expect(byKey('form-error'), findsOneWidget);
      expect(byKey('unsure-look'), findsOneWidget);
      expect(byKey('unsure-again'), findsNothing);
      app.losesAnswer('POST /invoices/i3/send', (request) => app.send('i3', request));
      await tapKey(tester, 'send-email');
      final keys = app.keysOf('POST /invoices/i3/send');
      expect(keys, hasLength(2));
      expect(keys.toSet(), hasLength(1));
      // This time it did: the invoice says so.
      expect(byKey('invoice-pay'), findsOneWidget);
    });

    testWidgets('that the API gave up on is sent anew only when somebody says so', (tester) async {
      final app = await open(tester, 'i3');
      await tapKey(tester, 'invoice-send');
      app.api.fails('POST /invoices/i3/send', 500, 'server_error');
      await tapKey(tester, 'send-email');
      app.api.on('POST /invoices/i3/send', (request) => app.send('i3', request));
      await scrollTo(tester, byKey('unsure-again'));
      await tapKey(tester, 'unsure-again');
      expect(app.keysOf('POST /invoices/i3/send').toSet(), hasLength(2));
      expect(byKey('invoice-pay'), findsOneWidget);
    });

    testWidgets('asks before a typed message is lost', (tester) async {
      await open(tester, 'i3');
      await tapKey(tester, 'invoice-send');
      await fill(tester, 'send-message', 'مرحبًا');
      await goBack(tester);
      expect(find.text(t('leave.title')), findsOneWidget);
      await tester.tap(find.text(t('leave.stay')));
      await tester.pumpAndSettle();
      expect(find.text('مرحبًا'), findsOneWidget);
    });

    testWidgets('one with nothing to pay on it does not go out', (tester) async {
      final app = InvoicesHarness()
        ..invoices = [
          invoiceJson('i3', status: 'draft', items: [itemJson('هدية', 0)]),
        ];
      await open(tester, 'i3', app: app);
      await tapKey(tester, 'invoice-send');
      expect(byKey('send-zero'), findsOneWidget);
      await tester.tap(byKey('send-email'));
      await tester.tap(byKey('send-myself'));
      await tester.pumpAndSettle();
      expect(app.api.requests.where((r) => r.method == 'POST'), isEmpty);
    });

    testWidgets('one that was cancelled meanwhile says so', (tester) async {
      final app = await open(tester, 'i3');
      await tapKey(tester, 'invoice-send');
      app.put(invoiceJson('i3', number: 'INV-0013', status: 'void'));
      app.api.fails('POST /invoices/i3/send', 409, 'invoice_is_void');
      await tapKey(tester, 'send-email');
      expect(byKey('no-send'), findsOneWidget);
      expect(byKey('send-email'), findsNothing);
    });
  });
}
