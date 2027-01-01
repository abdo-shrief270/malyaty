import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/transactions/presentation/templates_screen.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// What the app says after an action never covers the button at the bottom of the page, on a phone of 320 x 640.
void main() {
  Rect message(WidgetTester tester) =>
      tester.getRect(find.descendant(of: find.byType(SnackBar), matching: find.byType(Material)).first);

  for (final (language, scale) in [('ar', 1.0), ('ar', 1.5), ('en', 2.0)]) {
    testWidgets('it stands over the button with the bar of the app under it ($language, $scale)', (tester) async {
      final h = EntriesHarness(language: language);
      await h.openList(tester);
      tester.platformDispatcher.textScaleFactorTestValue = scale;
      await tester.pumpAndSettle();
      await tapKey(tester, 'transactions-add');
      await fill(tester, 'entry-amount', '20');
      await tapKey(tester, 'entry-save');
      expect(find.text(t('transactions.added', language: language)), findsOneWidget);
      expect(message(tester).bottom, lessThanOrEqualTo(tester.getRect(byKey('transactions-add')).top));
      // The next one can be added at once.
      await tester.tap(byKey('transactions-add'));
      await tester.pumpAndSettle();
      expect(byKey('entry-amount'), findsOneWidget);
    });

    testWidgets('and on a page of its own ($language, $scale)', (tester) async {
      final h = EntriesHarness(language: language)..templates = [templateJson('rent', 'الإيجار')];
      h.knowsTemplate('rent');
      await h.start(tester, openTemplates);
      tester.platformDispatcher.textScaleFactorTestValue = scale;
      await tester.pumpAndSettle();
      await tapKey(tester, 'more-rent');
      await tapKey(tester, 'template-favor');
      expect(message(tester).bottom, lessThanOrEqualTo(tester.getRect(byKey('templates-add')).top));
    });

    testWidgets('and over the keyboard ($language, $scale)', (tester) async {
      final h = EntriesHarness(language: language);
      await h.start(tester, addTransaction);
      tester.platformDispatcher.textScaleFactorTestValue = scale;
      tester.view.viewInsets = const FakeViewPadding(bottom: 260);
      await tester.pumpAndSettle();
      showAppMessage(tester.element(byKey('entry-save')), t('transactions.added', language: language));
      await tester.pumpAndSettle();
      final button = tester.getRect(byKey('entry-save'));
      expect(button.bottom, lessThanOrEqualTo(640 - 260));
      expect(message(tester).bottom, lessThanOrEqualTo(button.top));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('it stands at the bottom of a page without one', (tester) async {
    final h = EntriesHarness();
    await h.start(tester, (context) => openTransaction(context, 'e3'));
    await tapKey(tester, 'entry-post');
    expect(message(tester).bottom, greaterThan(600));
  });

  testWidgets('it looks at the page that is in front once the one that said it is closed', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    await tapKey(tester, 'transaction-e4');
    await tapKey(tester, 'entry-delete');
    await tapText(tester, t('transactions.delete'));
    expect(find.text(t('transactions.deleted')), findsOneWidget);
    expect(message(tester).bottom, lessThanOrEqualTo(tester.getRect(byKey('transactions-add')).top));
  });

  testWidgets('it makes room for the button of a page that is opened while it is there', (tester) async {
    final h = EntriesHarness();
    // No button is pinned to the page of a transaction, and one is to its form.
    await h.start(tester, (context) => openTransaction(context, 'e3'));
    await tapKey(tester, 'entry-post');
    expect(message(tester).bottom, greaterThan(600));
    await tapKey(tester, 'entry-edit');
    final button = tester.getRect(byKey('entry-save'));
    expect(find.text(t('transactions.added')).hitTestable(), findsOneWidget);
    expect(message(tester).bottom, lessThanOrEqualTo(button.top));
    await tester.tap(byKey('entry-save'));
    await tester.pumpAndSettle();
    // It leaves when it would have, and the next one comes as ever.
    await tester.pump(const Duration(seconds: 5));
    await tester.pumpAndSettle();
    expect(find.byType(SnackBar), findsNothing);
    showAppMessage(tester.element(find.byType(AppPage).last), 'x');
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
    expect(tester.hasRunningAnimations, isTrue);
    await tester.pumpAndSettle();
    expect(find.text('x').hitTestable(), findsOneWidget);
  });

  testWidgets('moving does not make it stay longer, and a question leaves it where it is', (tester) async {
    final h = EntriesHarness();
    await h.start(tester, (context) => openTransaction(context, 'e3'));
    final page = tester.element(find.byType(AppPage).last);
    showAppMessage(page, 'x');
    await tester.pumpAndSettle();
    final low = message(tester).bottom;
    unawaited(showAppConfirm(page, title: 'a', message: 'b', confirmLabel: 'c'));
    await tester.pumpAndSettle();
    expect(message(tester).bottom, low);
    await tester.tap(find.text('c'));
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    await tapKey(tester, 'entry-edit');
    expect(message(tester).bottom, lessThan(low));
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    expect(find.byType(SnackBar), findsNothing);
  });
}
