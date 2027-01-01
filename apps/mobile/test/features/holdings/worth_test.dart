import 'package:flutter/semantics.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/holdings/holdings_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart' show SizedBox;

import 'support.dart';

/// All somebody owns less what they owe.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('the total, how it went, and every line leads to its record ($language)', (tester) async {
      final h = OwnedHarness(language: language);
      await h.start(tester, openWorth);
      expect(inside('net-worth', '941,850'), findsOneWidget);
      expect(inside('net-worth', '31,200'), findsOneWidget);
      await scrollTo(tester, byKey('owned-gold'));
      expect(inside('owned-gold', '248,000'), findsOneWidget);
      expect(
        inside(
          'owned-gold',
          h.s('worth.gram.today', {'price': language == 'ar' ? '\u20666,200\u2069 ج.م' : 'EGP 6,200'}),
        ),
        findsOneWidget,
      );
      await tapKey(tester, 'owned-car');
      expect(byKey('holding-worth'), findsOneWidget);
      await goBack(tester);
      await scrollTo(tester, byKey('owed-loan'));
      expect(inside('owed-loan', language == 'ar' ? 'بقي 7 أقساط' : '7 payments left'), findsOneWidget);
      await scrollTo(tester, byKey('owed-more-3'));
      expect(inside('owed-more-3', h.s('worth.smaller')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a finger on the line says the day and the amounts, and so does a screen reader', (tester) async {
    final handle = tester.ensureSemantics();
    final h = OwnedHarness(language: 'en');
    await h.start(tester, openWorth, small: false);
    await scrollTo(tester, byKey('worth-chart'));
    expect(find.text('EGP, thousands'), findsOneWidget);
    final chart = tester.getRect(byKey('worth-chart'));
    await tester.tapAt(chart.centerLeft + const Offset(2, 0));
    await tester.pumpAndSettle();
    expect(inside('chart-shown', 'Dec 22, 2025: EGP 911,000'), findsOneWidget);
    expect(inside('chart-shown', 'You own: EGP 942,000'), findsOneWidget);
    final node = tester.getSemantics(byKey('worth-chart'));
    expect(node.value, 'Dec 22, 2025: EGP 911,000');
    tester.binding.performSemanticsAction(
      SemanticsActionEvent(type: SemanticsAction.increase, viewId: tester.view.viewId, nodeId: node.id),
    );
    await tester.pumpAndSettle();
    expect(tester.getSemantics(byKey('worth-chart')).value, 'Jan 22, 2026: EGP 905,000');
    handle.dispose();
  });

  testWidgets('the same numbers as a list, the latest first', (tester) async {
    final h = OwnedHarness();
    await h.start(tester, openWorth);
    await tapText(tester, t('worth.chart.as_table'));
    expect(byKey('worth-chart'), findsNothing);
    await scrollTo(tester, byKey('point-2026-12-22'));
    expect(inside('point-2026-12-22', '943,000'), findsOneWidget);
    await tapText(tester, t('worth.chart.as_line'));
    expect(byKey('worth-chart'), findsOneWidget);
  });

  testWidgets('hidden balances are in no corner of the picture', (tester) async {
    final h = OwnedHarness()..hideBalances();
    await h.start(tester, openWorth, small: false);
    for (final amount in ['941,850', '31,200', '900k', '920k', '943']) {
      expect(find.textContaining(amount, findRichText: true), findsNothing, reason: amount);
    }
    await tester.tap(byKey('worth-chart'));
    await tester.pumpAndSettle();
    expect(find.textContaining('000'), findsNothing);
  });

  testWidgets('what is not counted is named, with what to do about it', (tester) async {
    final h = OwnedHarness(language: 'en')
      ..withoutPrice = [
        {'id': 'gold', 'name': 'Ring'},
      ]
      ..missingCurrencies = ['USD']
      ..leavesOut = ['dues', 'loans_of_the_future'];
    await h.start(tester, openWorth);
    expect(inside('gap-price', 'Ring'), findsOneWidget);
    expect(inside('gap-currency', 'USD'), findsOneWidget);
    expect(byKey('left-out-dues'), findsOneWidget);
    await tapText(tester, h.s('worth.price.type_gold'));
    await fill(tester, 'price-amount', '6300');
    await tapKey(tester, 'price-save');
    expect(h.api.lastBody('PUT /metal-prices/override'), {
      'metal': 'gold',
      'karat': 21,
      'price_per_gram': money(630000),
    });
    expect(byKey('gap-price'), findsNothing);
  });

  testWidgets('a viewer is told whom to ask, and is offered nothing they may not do', (tester) async {
    final h = OwnedHarness(permissions: ownerViewerRights, members: 3)
      ..withoutPrice = [
        {'id': 'gold', 'name': 'خاتم'},
      ]
      ..missingCurrencies = ['USD'];
    await h.start(tester, openWorth);
    expect(inside('gap-price', t('worth.missing.price_ask')), findsOneWidget);
    expect(inside('gap-currency', t('worth.missing.currency_ask')), findsOneWidget);
    expect(find.text(t('worth.price.type_gold')), findsNothing);
    expect(byKey('worth-add'), findsNothing);
    expect(byKey('worth-zakat'), findsNothing);
  });

  testWidgets('nothing yet says what to add, and to a viewer only that there is nothing', (tester) async {
    final h = OwnedHarness()..switchWorkspace('01WSSHOP');
    await h.start(tester, openWorth);
    expect(find.text(t('worth.empty')), findsOneWidget);
    expect(byKey('net-worth'), findsNothing, reason: 'a zero would say that somebody owns nothing');
    await tester.pumpWidget(const SizedBox());
    final viewer = OwnedHarness(permissions: ownerViewerRights)..switchWorkspace('01WSSHOP');
    await viewer.start(tester, openWorth);
    expect(find.text(t('worth.empty_viewer')), findsOneWidget);
  });

  testWidgets('it loads, fails and comes again', (tester) async {
    final h = OwnedHarness();
    h.api.fails('GET /net-worth', 500, 'server_error');
    await h.start(tester, openWorth);
    expect(byKey('net-worth'), findsNothing);
    h.api.on('GET /net-worth', (request) => FakeApi.jsonResponse({'data': h.netWorth(request)}));
    await tapText(tester, t('common.try_again'));
    expect(byKey('net-worth'), findsOneWidget);
  });

  testWidgets('offline it is the last answer and says so, never that there is nothing', (tester) async {
    final h = OwnedHarness();
    await h.start(tester, openWorth);
    h.api.fails('GET /net-worth', 502, 'server_error');
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await scrollTo(tester, find.text(t('home.offline')));
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(inside('net-worth', '941,850'), findsOneWidget);
  });

  testWidgets('something recorded elsewhere loads it again, and another workspace closes it', (tester) async {
    final h = OwnedHarness();
    await h.start(tester, openWorth);
    h
      ..owes = []
      ..container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(inside('net-worth', '974,250'), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('net-worth'), findsNothing);
    expect(find.text('ذهب زينب'), findsNothing);
  });

  testWidgets('from the navigation, and what was sold or ended has a list of its own', (tester) async {
    final h = OwnedHarness();
    await h.pump(tester, small: true);
    await tapKey(tester, 'nav-holdings');
    await tapKey(tester, 'worth-ended');
    await tapText(tester, 'كاميرا قديمة');
    expect(byKey('holding-ended'), findsOneWidget);
  });

  group('the home widget', () {
    testWidgets('says the total and where it went, and opens the page', (tester) async {
      final h = OwnedHarness();
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('home-net-worth'));
      expect(inside('home-net-worth', '941,850'), findsOneWidget);
      await tapKey(tester, 'home-net-worth');
      expect(byKey('net-worth'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('with nothing in it offers to add something', (tester) async {
      final h = OwnedHarness()..switchWorkspace('01WSSHOP');
      await h.pump(tester, small: true);
      expect(find.text(t('worth.widget_empty')), findsOneWidget);
      await tapText(tester, t('worth.add'));
      expect(byKey('holding-name'), findsOneWidget);
    });

    testWidgets('without the module nothing is asked', (tester) async {
      final h = OwnedHarness(permissions: workRights);
      await h.pump(tester, small: true);
      expect(byKey('nav-holdings'), findsNothing);
      expect(byKey('net-worth-widget'), findsNothing);
      expect(h.api.sent('GET /net-worth'), isEmpty);
    });
  });
}
