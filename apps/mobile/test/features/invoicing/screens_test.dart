import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/projects/projects_feature.dart' show Project, openProject;
import 'package:malyaty/features/invoicing/presentation/invoice_form_screen.dart';
import 'package:malyaty/features/invoicing/presentation/settings_screen.dart';
import 'package:material_ui/material_ui.dart' show ListView, Offset;

import 'support.dart';

/// Every screen on a small phone with large text, in both languages: nothing is cut, and nothing is too large.
void main() {
  for (final language in ['ar', 'en']) {
    group(language, () {
      InvoicesHarness app() => InvoicesHarness(language: language, source: FakeAttachmentSource());

      Future<void> allOf(WidgetTester tester) async {
        final list = find.byType(ListView).hitTestable().last;
        for (var i = 0; i < 12; i++) {
          await tester.drag(list, const Offset(0, -400));
          await tester.pumpAndSettle();
        }
      }

      testWidgets('the list, an invoice that is late and partly paid, and its sheet', (tester) async {
        await app().openInvoiceList(tester);
        await allOf(tester);
        await tapKey(tester, 'invoice-i2');
        await allOf(tester);
      });

      testWidgets('recording a payment from another currency', (tester) async {
        final it = app();
        await it.openInvoiceList(tester);
        await tapKey(tester, 'invoice-i1');
        await tapKey(tester, 'invoice-pay');
        await tapKey(tester, 'pay-account');
        await tapKey(tester, 'pick-dollars');
        await tapKey(tester, 'pay-more');
        await allOf(tester);
      });

      testWidgets('sending', (tester) async {
        await app().openInvoiceList(tester);
        await tapKey(tester, 'invoice-i3');
        await tapKey(tester, 'invoice-send');
        await allOf(tester);
      });

      testWidgets('the form with stages and hours, and its sheets', (tester) async {
        final it = app();
        final project = Project.fromJson(it.projects.first);
        await it.start(tester, (context) => writeInvoice(context, project: project, milestoneIds: ['s1']));
        await tapKey(tester, 'add-hours');
        await tapKey(tester, 'hours-add');
        await tapKey(tester, 'line-1');
        await fill(tester, 'line-price', '90071992547');
        await tapKey(tester, 'line-done');
        await tapKey(tester, 'add-stage');
        await tapKey(tester, 'stage-s2');
        await tapKey(tester, 'form-more');
        await allOf(tester);
        await tapKey(tester, 'form-look');
        await allOf(tester);
      });

      testWidgets('the details', (tester) async {
        await app().start(tester, openInvoiceDetails);
        await allOf(tester);
        await tapKey(tester, 'details-look');
      });

      testWidgets('on the home page and in a project', (tester) async {
        final it = app()..withWidget = true;
        await it.start(tester, (context) => openProject(context, 'site'));
        await allOf(tester);
        await goBack(tester);
        await scrollTo(tester, byKey('invoices-unpaid'));
      });
    });
  }
}
