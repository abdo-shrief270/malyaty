import 'dart:async';
import 'dart:ui' as ui;

import 'package:flutter/foundation.dart' show Uint8List;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/api/api_client.dart' show UploadFile;
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:malyaty/features/invoicing/data/logo_picture.dart';
import 'package:malyaty/features/invoicing/presentation/settings_screen.dart';

import 'support.dart';

const save = 'PATCH /invoice-settings';
const putLogo = 'PUT /invoice-settings/logo';

void main() {
  Future<InvoicesHarness> open(WidgetTester tester, {InvoicesHarness? app, bool small = true}) async {
    final harness = app ?? InvoicesHarness();
    await harness.start(tester, openInvoiceDetails, small: small);
    return harness;
  }

  testWidgets('is a row under More, and sends only what is different', (tester) async {
    final app = InvoicesHarness();
    await app.pump(tester, small: true);
    await tester.tap(find.text(t('shell.more')));
    await tester.pumpAndSettle();
    await tapKey(tester, 'more-invoices');
    await fill(tester, 'details-business_name', 'استوديو سارة');
    await fill(tester, 'details-due_days', '٣٠');
    await tapKey(tester, 'details-save');
    expect(app.api.lastBody(save), {'business_name': 'استوديو سارة', 'due_days': 30});
    expect(find.text(t('common.saved')), findsOneWidget);
    // Nothing is left to ask about.
    await goBack(tester);
    expect(find.text(t('leave.title')), findsNothing);
  });

  testWidgets('the next number goes in its three parts', (tester) async {
    final app = await open(tester);
    await fill(tester, 'details-next_number', '2027/005');
    await tapKey(tester, 'details-save');
    expect(app.api.lastBody(save), {'prefix': '2027/', 'next_number': 5, 'digits': 3});
    await fill(tester, 'details-next_number', 'INV');
    await fill(tester, 'details-due_days', '400');
    await tapKey(tester, 'details-save');
    expect(app.api.sent(save), hasLength(1));
    expect(find.text(t('invoices.details.next_wrong')), findsOneWidget);
    expect(find.text(t('invoices.details.days_wrong')), findsOneWidget);
  });

  testWidgets('what the API refuses stands at its field', (tester) async {
    final app = await open(tester);
    app.api.fails(
      save,
      422,
      'validation_failed',
      details: {
        'fields': {
          'next_number': ['There is an invoice with this number.'],
        },
      },
    );
    await fill(tester, 'details-next_number', 'INV-0002');
    await tapKey(tester, 'details-save');
    await scrollTo(tester, find.text('There is an invoice with this number.'));
    expect(find.text('INV-0002'), findsOneWidget);
  });

  testWidgets('who does not manage invoices sees them and cannot change them', (tester) async {
    await open(
      tester,
      app: InvoicesHarness(permissions: seeingRights)..settings = settingsJson(logo: true, can: false),
    );
    expect(byKey('details-read-only'), findsOneWidget);
    expect(byKey('details-save'), findsNothing);
    expect(byKey('logo-change'), findsNothing);
    expect(byKey('logo-remove'), findsNothing);
    expect(find.text(secretBank), findsOneWidget);
    await tapKey(tester, 'details-look');
    expect(byKey('invoice-sheet'), findsOneWidget);
  });

  testWidgets('shows how an invoice looks with what is typed, before it is saved', (tester) async {
    final app = await open(tester, app: InvoicesHarness(language: 'en'));
    await fill(tester, 'details-business_name', 'Studio Sara');
    await tapKey(tester, 'language-en');
    await tapKey(tester, 'details-look');
    expect(inside('invoice-sheet', 'Studio Sara'), findsWidgets);
    expect(inside('invoice-sheet', t('invoices.sheet.to_pay', language: 'en')), findsOneWidget);
    expect(app.api.sent(save), isEmpty);
  });

  testWidgets('an answer that was lost is found out by asking', (tester) async {
    final app = await open(tester);
    app.losesAnswer(save, (_) {
      app.settings = {...app.settings, 'tagline': 'هوية'};
      return http.Response('', 204);
    });
    await fill(tester, 'details-tagline', 'هوية');
    await tapKey(tester, 'details-save');
    expect(byKey('form-error'), findsNothing);
    expect(find.text(t('common.saved')), findsOneWidget);
    app.losesAnswer(save, null);
    await fill(tester, 'details-tagline', 'شعارات');
    await tapKey(tester, 'details-save');
    expect(byKey('form-error'), findsOneWidget);
    expect(find.text('شعارات'), findsOneWidget);
  });

  testWidgets('what is typed while it is saved stays, and is still to be saved', (tester) async {
    final app = await open(tester);
    final answer = Completer<http.Response>();
    app.api.on(save, (_) => answer.future);
    await fill(tester, 'details-tagline', 'هوية');
    await tester.tap(byKey('details-save'));
    await tester.pump();
    await type(tester, 'details-tagline', 'هوية بصرية');
    await type(tester, 'details-address', 'الجيزة');
    app.settings = {...app.settings, 'tagline': 'هوية'};
    answer.complete(FakeApi.jsonResponse({'data': app.settings}));
    await tester.pumpAndSettle();
    expect(find.text('هوية بصرية'), findsOneWidget);
    expect(find.text('الجيزة'), findsOneWidget);
    await tapKey(tester, 'details-save');
    expect(app.api.lastBody(save), {'tagline': 'هوية بصرية', 'address': 'الجيزة'});
  });

  testWidgets('asks before what was typed is lost', (tester) async {
    await open(tester);
    await fill(tester, 'details-payment_details', 'IBAN');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
  });

  testWidgets('an answer that comes after the workspace changed says nothing there', (tester) async {
    final app = await open(tester);
    final answer = Completer<http.Response>();
    app.api.on(save, (_) => answer.future);
    await fill(tester, 'details-tagline', 'هوية');
    await tester.tap(byKey('details-save'));
    await tester.pump();
    app.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    answer.complete(FakeApi.jsonResponse({'data': app.settings}));
    await tester.pumpAndSettle();
    expect(find.text(t('common.saved')), findsNothing);
    expect(byKey('details-save'), findsNothing);
  });

  testWidgets('says that they did not load, and tries again', (tester) async {
    final app = InvoicesHarness()..api.fails('GET /invoice-settings', 500, 'server_error');
    await open(tester, app: app);
    expect(byKey('details-save'), findsNothing);
    app.api.json('GET /invoice-settings', {'data': app.settings});
    await tester.tap(find.text(t('common.try_again')));
    await tester.pumpAndSettle();
    expect(byKey('details-save'), findsOneWidget);
  });

  group('the logo', () {
    Future<InvoicesHarness> pick(WidgetTester tester, {InvoicesHarness? app}) async {
      final harness = app ?? InvoicesHarness(source: FakeAttachmentSource()..next = [phoneFile('logo.png')]);
      await open(tester, app: harness);
      await tapKey(tester, 'logo-change');
      await tapKey(tester, 'logo-from-gallery');
      return harness;
    }

    testWidgets('is saved at once, and what is typed stays', (tester) async {
      final app = InvoicesHarness(source: FakeAttachmentSource()..next = [phoneFile('logo.png')]);
      await open(tester, app: app);
      await fill(tester, 'details-tagline', 'هوية');
      await tapKey(tester, 'logo-change');
      // This phone has no camera.
      expect(byKey('logo-from-camera'), findsNothing);
      await tapKey(tester, 'logo-from-gallery');
      expect(app.api.sent(putLogo), hasLength(1));
      expect(app.api.sent(save), isEmpty);
      expect(find.text(t('invoices.details.logo_saved')), findsOneWidget);
      expect(find.text('هوية'), findsOneWidget);
      await tapKey(tester, 'logo-remove');
      expect(app.api.sent('DELETE /invoice-settings/logo'), hasLength(1));
      expect(byKey('logo-remove'), findsNothing);
    });

    testWidgets('that cannot be read is refused here', (tester) async {
      final app = InvoicesHarness(source: FakeAttachmentSource()..next = [phoneFile('logo.tiff')])
        ..makeLogo = (_) async => throw const UnusableLogo();
      await pick(tester, app: app);
      expect(byKey('logo-error'), findsOneWidget);
      expect(find.text(t('invoices.details.logo_wrong')), findsOneWidget);
      expect(app.api.sent(putLogo), isEmpty);
    });

    testWidgets('that the API refuses says why', (tester) async {
      final app = InvoicesHarness(source: FakeAttachmentSource()..next = [phoneFile('logo.png')]);
      app.api.fails(putLogo, 507, 'storage_limit_reached');
      await pick(tester, app: app);
      expect(byKey('logo-error'), findsOneWidget);
    });

    testWidgets('nobody picked changes nothing', (tester) async {
      final app = await pick(tester, app: InvoicesHarness(source: FakeAttachmentSource()));
      expect(app.api.sent(putLogo), isEmpty);
      expect(byKey('logo-error'), findsNothing);
    });

    testWidgets('that was saved while the answer was lost is found out', (tester) async {
      final app = InvoicesHarness(source: FakeAttachmentSource()..next = [phoneFile('logo.png')]);
      app.losesAnswer(putLogo, (_) {
        app.settings = {...app.settings, 'logo': logoJson('logo2')};
        return http.Response('', 204);
      });
      await pick(tester, app: app);
      expect(byKey('logo-error'), findsNothing);
      expect(byKey('logo-remove'), findsOneWidget);
    });

    testWidgets('goes as it is when it fits, gets smaller when it does not, and is refused when it is no picture', (
      tester,
    ) async {
      await tester.runAsync(() async {
        Future<Uint8List> picture(int width, int height) async {
          final recorder = ui.PictureRecorder();
          ui.Canvas(recorder).drawColor(const ui.Color(0xFF1D55E8), ui.BlendMode.src);
          final image = await recorder.endRecording().toImage(width, height);
          return (await image.toByteData(format: ui.ImageByteFormat.png))!.buffer.asUint8List();
        }

        PhoneFile file(Uint8List bytes) => PhoneFile(
          name: 'logo.png',
          size: bytes.length,
          upload: UploadFile.bytes(bytes, name: 'logo.png'),
        );
        Future<(int, int)> sizeOf(UploadFile file) async {
          final image = (await (await ui.instantiateImageCodec(await file.read())).getNextFrame()).image;
          return (image.width, image.height);
        }

        final small = file(await picture(400, 200));
        expect(await logoOf(small), same(small.upload));
        expect(await sizeOf(await logoOf(file(await picture(2400, 1200)))), (1000, 500));
        expect(await sizeOf(await logoOf(file(await picture(600, 2400)))), (250, 1000));
        await expectLater(logoOf(phoneFile('logo.png')), throwsA(isA<UnusableLogo>()));
      });
    });
  });
}
