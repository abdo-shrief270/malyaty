import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/zakat/zakat_feature.dart';

import '../goals/support.dart' show chooseDay;
import 'support.dart';

/// Paying zakat, and what counts for it.
void main() {
  Future<ZakatHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    int members = 1,
    bool isPart = false,
    void Function(ZakatHarness h)? prepare,
  }) async {
    final h = ZakatHarness(language: language, members: members);
    prepare?.call(h);
    await h.start(tester, openZakat);
    await tapKey(tester, isPart ? 'zakat-part' : 'zakat-paid');
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('all of it: kept first, then paid without an amount ($language)', (tester) async {
      final h = await open(tester, language: language);
      expect(byKey('zakat-amount-EGP'), findsNothing);
      await tapKey(tester, 'zakat-save');
      expect(h.api.sent('POST /zakat/calculate'), hasLength(1));
      // The workspace may have another day: the API says which one it is.
      expect(h.api.lastBody(h.payRoute('now')), {'account_id': 'cash'});
      expect(find.text(h.s('zakat.pay.done_all')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a part, on a day before', (tester) async {
    final h = await open(tester, isPart: true);
    await tapKey(tester, 'zakat-save');
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'zakat-amount-EGP', '20000');
    await tapKey(tester, 'zakat-save');
    expect(h.api.sent('POST /zakat/calculate'), isEmpty);
    expect(find.textContaining('14,618.75'), findsWidgets);
    await fill(tester, 'zakat-amount-EGP', '5000');
    await tapKey(tester, 'zakat-day');
    await chooseDay(tester, '15');
    await tapKey(tester, 'zakat-save');
    expect(h.api.lastBody(h.payRoute('now')), {
      'account_id': 'cash',
      'occurred_on': '2026-12-15',
      'amount': money(500000),
    });
    await scrollTo(tester, byKey('zakat-hero'));
    expect(inside('zakat-hero', '9,618.75'), findsOneWidget);
  });

  testWidgets('from an account in another currency it asks what left it', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'zakat-account');
    await tapText(tester, 'توفير بالدولار');
    await fill(tester, 'zakat-amount-USD', '300');
    await tapKey(tester, 'zakat-save');
    expect(h.api.lastBody(h.payRoute('now'))['amount'], money(30000, 'USD'));
  });

  testWidgets('it came to something else: nothing is recorded before somebody saw it', (tester) async {
    final h = await open(tester, prepare: (h) => h.keptDue = 1500000);
    await tapKey(tester, 'zakat-save');
    expect(byKey('zakat-moved'), findsOneWidget);
    expect(h.paidOnce, 0);
    await tapKey(tester, 'zakat-save');
    expect(h.paidOnce, 1);
    expect(h.api.sent('POST /zakat/calculate'), hasLength(1));
  });

  testWidgets('the figures were not kept: nothing is paid, and it says so', (tester) async {
    final h = await open(tester);
    h.api.fails('POST /zakat/calculate', 502, 'server_error');
    await tapKey(tester, 'zakat-save');
    expect(find.text(t('zakat.pay.not_kept')), findsOneWidget);
    expect(byKey('unsure-again'), findsNothing);
    expect(h.paidOnce, 0);
    h.api.fails(
      'POST /zakat/calculate',
      422,
      'exchange_rate_missing',
      details: {
        'currencies': ['USD'],
      },
    );
    await tapKey(tester, 'zakat-save');
    expect(find.text(t('zakat.pay.no_rate').replaceFirst('{currencies}', 'USD')), findsOneWidget);
    h.api.fails('POST /zakat/calculate', 409, 'zakat_has_payments');
    await tapKey(tester, 'zakat-save');
    expect(find.text(t('zakat.error.has_payments')), findsOneWidget);
  });

  testWidgets('a lost answer: saving again as it is pays once, and the warning stays', (tester) async {
    final h = await open(
      tester,
      prepare: (h) => h.calculation = calculationJson('now', payments: [paymentJson('p', 1)]),
    );
    final route = h.payRoute('now');
    h.api.on(route, (request) {
      h.pay('now', request);
      return FakeApi.error(504, 'server_error', 'No.');
    });
    await tapKey(tester, 'zakat-save');
    expect(find.text(t('zakat.pay.unsure.lost')), findsOneWidget);
    h.api.fails(route, 429, 'rate_limited');
    await tapKey(tester, 'zakat-save');
    expect(find.text(t('zakat.pay.unsure.lost')), findsOneWidget);
    h.knowsYear('now');
    await tapKey(tester, 'zakat-save');
    expect(h.paidOnce, 1);
    expect(h.keysOf(route).toSet(), hasLength(1));
  });

  testWidgets('one that waits for an approval says so', (tester) async {
    await open(tester, prepare: (h) => h.needsApproval = true);
    await tapKey(tester, 'zakat-save');
    expect(find.text(t('transactions.needs_approval')), findsOneWidget);
  });

  testWidgets('from a shared account the others see it, from a private one they do not', (tester) async {
    await open(tester, members: 2);
    await scrollTo(tester, byKey('zakat-seen'));
    await tapKey(tester, 'zakat-account');
    await tapText(tester, 'محفظة الهاتف');
    expect(byKey('zakat-seen'), findsNothing);
  });

  testWidgets('what was chosen is not lost without a question', (tester) async {
    await open(tester);
    await tapKey(tester, 'zakat-account');
    await tapText(tester, 'حساب الراتب');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
  });

  group('what counts', () {
    Future<ZakatHarness> change(WidgetTester tester, {String language = 'ar'}) async {
      final h = ZakatHarness(language: language);
      await h.start(tester, openZakat);
      await tapText(tester, h.s('zakat.change'));
      return h;
    }

    for (final language in ['ar', 'en']) {
      testWidgets('only what was changed is sent, the choices all together ($language)', (tester) async {
        final h = await change(tester, language: language);
        expect(byKey('start-hijri'), findsOneWidget);
        await tapKey(tester, 'choice-holding-car');
        await tapKey(tester, 'choice-scheduled_item-loan');
        await tapKey(tester, 'profile-save');
        expect(h.api.lastBody('PUT /zakat/profile'), {
          'choices': [
            {'type': 'holding', 'id': 'car', 'counts': true},
            {'type': 'scheduled_item', 'id': 'loan', 'counts': false},
          ],
        });
        expect(tester.takeException(), isNull);
      });
    }

    testWidgets('back to the usual, with silver and the gregorian year', (tester) async {
      final h = ZakatHarness();
      h.profile = {
        ...h.profile,
        'choices': [choiceJson('account', 'cash', 'محفظة', counts: false, usual: true)],
      };
      await h.start(tester, openZakat);
      await tapText(tester, t('zakat.change'));
      await tapKey(tester, 'calendar-gregorian');
      expect(byKey('start-hijri'), findsNothing);
      expect(find.text(t('zakat.setup.rate_gregorian')), findsOneWidget);
      await tapKey(tester, 'basis-silver');
      await tapText(tester, t('zakat.setup.usual'));
      await tapKey(tester, 'profile-save');
      expect(h.api.lastBody('PUT /zakat/profile'), {
        'nisab_basis': 'silver',
        'calendar': 'gregorian',
        'choices': <Object>[],
      });
    });

    testWidgets('another day has no name in the other calendar before the API says it', (tester) async {
      final h = await change(tester);
      await tapKey(tester, 'zakat-start');
      await chooseDay(tester, '10');
      expect(byKey('start-hijri'), findsNothing);
      h.api.fails(
        'PUT /zakat/profile',
        422,
        'validation_failed',
        details: {
          'fields': {
            'hawl_starts_on': ['That day is still to come.'],
          },
        },
      );
      await tapKey(tester, 'profile-save');
      expect(find.text('That day is still to come.'), findsOneWidget);
      h.api.fails('PUT /zakat/profile', 502, 'server_error');
      await tapKey(tester, 'profile-save');
      expect(find.text(t('worth.form.unsure_change')), findsOneWidget);
    });

    testWidgets('it fails to load, and says so', (tester) async {
      final h = ZakatHarness();
      h.api.fails('GET /zakat/profile', 500, 'server_error');
      await h.start(tester, openZakat);
      await tapText(tester, t('zakat.change'));
      expect(byKey('profile-save'), findsNothing);
      expect(find.text(t('common.try_again')), findsOneWidget);
    });
  });
}
