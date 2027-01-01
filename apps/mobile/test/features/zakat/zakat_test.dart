import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:malyaty/features/zakat/zakat_feature.dart';

import '../goals/support.dart' show chooseDay;
import 'support.dart';

/// Somebody's own zakat.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('what it is, when it is due in both calendars, and how it is worked out ($language)', (tester) async {
      final h = ZakatHarness(language: language);
      await h.start(tester, openZakat);
      expect(inside('zakat-hero', h.s('zakat.hero')), findsOneWidget);
      expect(inside('zakat-hero', '14,618.75'), findsOneWidget);
      expect(
        find.text(
          language == 'ar' ? 'تستحق في 1 رمضان 1448، الموافق 8 فبراير 2027' : 'due on 1 Ramadan 1448, Feb 8, 2027',
        ),
        findsOneWidget,
      );
      await scrollTo(tester, byKey('counts-gold'));
      expect(inside('counts-gold', language == 'ar' ? 'ذهب، 40 جرامًا' : 'Gold, 40 g'), findsOneWidget);
      await scrollTo(tester, byKey('counts-owed'));
      expect(inside('counts-owed', '13,400'), findsOneWidget);
      await scrollTo(tester, byKey('counts-due'));
      expect(inside('counts-due', '2.5%'), findsOneWidget);
      await scrollTo(tester, byKey('nisab'));
      expect(inside('nisab', '527,000'), findsOneWidget);
      await scrollTo(tester, find.text(h.s('zakat.ask')));
      await scrollTo(tester, byKey('year-y1447'));
      expect(inside('year-y1447', '1447'), findsOneWidget);
      expect(inside('year-y1447', '12,900'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the first time it asks when the year began', (tester) async {
    final h = ZakatHarness()
      ..dueOn = null
      ..before = []
      ..profile = {...ZakatHarness().profile, 'is_saved': false, 'hawl_starts_on': null, 'hawl_starts_on_hijri': null};
    await h.start(tester, openZakat);
    expect(byKey('zakat-when'), findsNothing);
    expect(byKey('zakat-before'), findsNothing);
    await tapText(tester, t('zakat.start'));
    await tapKey(tester, 'zakat-start');
    await chooseDay(tester, '1');
    await tapKey(tester, 'profile-save');
    expect(h.api.lastBody('PUT /zakat/profile'), {
      'nisab_basis': 'gold',
      'calendar': 'hijri',
      'hawl_starts_on': '2026-12-01',
    });
    expect(find.text(t('common.saved')), findsOneWidget);
  });

  testWidgets('without a price there is no figure, and the price is typed from here', (tester) async {
    final h = ZakatHarness()..due = null;
    h.profile = {...h.profile, 'nisab_basis': 'silver'};
    await h.start(tester, openZakat);
    expect(find.text(t('zakat.no_figure')), findsOneWidget);
    expect(byKey('zakat-paid'), findsNothing);
    await scrollTo(tester, byKey('nisab'));
    expect(find.text(t('zakat.nisab.unknown_silver')), findsOneWidget);
    await tapKey(tester, 'nisab-price');
    await fill(tester, 'price-amount', '80');
    h.due = 1461875;
    await tapKey(tester, 'price-save');
    expect(h.api.lastBody('PUT /metal-prices/override')['metal'], 'silver');
    await scrollTo(tester, byKey('zakat-hero'));
    expect(inside('zakat-hero', '14,618.75'), findsOneWidget);
  });

  testWidgets('what is missing keeps somebody from paying, and says so', (tester) async {
    final h = ZakatHarness()..missingCurrencies = ['USD'];
    await h.start(tester, openZakat);
    expect(byKey('gap-currency'), findsOneWidget);
    await scrollTo(tester, find.text(t('zakat.blocked')));
    expect(byKey('zakat-paid'), findsNothing);
  });

  testWidgets('less than the least amount: nothing is due', (tester) async {
    final h = ZakatHarness()..isMore = false;
    await h.start(tester, openZakat);
    await scrollTo(tester, byKey('nisab'));
    expect(inside('nisab', t('zakat.nisab.less_gold').split('{').first.trim()), findsOneWidget);
    expect(byKey('zakat-paid'), findsNothing);
    expect(byKey('counts-due'), findsNothing);
  });

  testWidgets('something was paid: it is what is left, as it was then, and each payment leads to its transaction', (
    tester,
  ) async {
    final h = ZakatHarness()..calculation = calculationJson('now', payments: [paymentJson('p9', 1000000)]);
    await h.start(tester, openZakat);
    expect(inside('zakat-hero', t('zakat.hero_left')), findsOneWidget);
    expect(inside('zakat-hero', '4,618.75'), findsWidgets);
    await scrollTo(tester, byKey('payment-p9'));
    expect(inside('payment-p9', '10,000'), findsOneWidget);
    expect(byKey('counts-gold'), findsNothing, reason: 'it was worked out before');
    await scrollTo(tester, byKey('zakat-before'));
    expect(byKey('year-now'), findsNothing, reason: 'it is no year before');
    await tapKey(tester, 'zakat-paid');
    h.knowsYear('now');
    await tapKey(tester, 'zakat-save');
    expect(h.api.sent('POST /zakat/calculate'), isEmpty);
    expect(h.calculation!['is_paid'], isTrue);
    expect(find.text(t('zakat.pay.done_all')), findsOneWidget);
    await scrollTo(tester, byKey('zakat-hero'));
    expect(inside('zakat-hero', t('zakat.all_paid')), findsOneWidget);
    expect(byKey('zakat-paid'), findsNothing);
  });

  testWidgets('the rest of a year before', (tester) async {
    final h = ZakatHarness();
    h
      ..before = [
        calculationJson(
          'old',
          due: 1000000,
          dueOn: '2025-03-01',
          calendar: 'gregorian',
          payments: [paymentJson('a', 400000), paymentJson('b', 100000, counts: false)],
        ),
      ]
      ..knowsYear('old');
    await h.start(tester, openZakat);
    await scrollTo(tester, byKey('year-old'));
    expect(inside('year-old', '2025'), findsOneWidget);
    expect(inside('year-old', '5,000'), findsWidgets);
    await tapText(tester, '2025');
    expect(byKey('payment-b'), findsOneWidget);
    await tester.tapAt(const Offset(10, 10));
    await tester.pumpAndSettle();
    await tapKey(tester, 'pay-rest-old');
    expect(inside('zakat-to-pay', '5,000'), findsOneWidget);
    await tapKey(tester, 'zakat-save');
    expect(h.api.sent(h.payRoute('old')), hasLength(1));
  });

  testWidgets('a viewer sees it and is offered nothing', (tester) async {
    final h = ZakatHarness(permissions: zakatViewerRights, members: 2)..dueOn = null;
    await h.start(tester, openZakat);
    expect(find.text(t('zakat.first_viewer')), findsOneWidget);
    expect(find.text(t('zakat.change')), findsNothing);
    expect(byKey('zakat-paid'), findsNothing);
    await scrollTo(tester, find.text(t('zakat.only_you')));
  });

  testWidgets('offline it is the last answer, and nothing is paid of it', (tester) async {
    final h = ZakatHarness();
    await h.start(tester, openZakat);
    h.api.fails('GET /zakat', 502, 'server_error');
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(inside('zakat-hero', '14,618.75'), findsOneWidget);
    expect(byKey('zakat-paid'), findsNothing);
  });

  testWidgets('it fails, and comes when it is asked for again; another workspace closes it', (tester) async {
    final h = ZakatHarness();
    h.api.fails('GET /zakat', 500, 'server_error');
    await h.start(tester, openZakat);
    expect(byKey('zakat-hero'), findsNothing);
    h.api.on('GET /zakat', (request) => FakeApi.jsonResponse({'data': h.estimate(request)}));
    await tapText(tester, t('common.try_again'));
    expect(byKey('zakat-hero'), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('zakat-hero'), findsNothing);
  });

  testWidgets('from the navigation, and from what is owned', (tester) async {
    final h = ZakatHarness();
    await h.start(tester, (context) => openZakat(context));
    await goBack(tester);
    await h.pump(tester, small: true);
    await tapText(tester, t('nav.holdings'));
    await tapKey(tester, 'worth-zakat');
    expect(byKey('zakat-hero'), findsOneWidget);
  });
}
