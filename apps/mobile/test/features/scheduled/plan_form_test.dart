import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_form_screen.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_item_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../transactions/support.dart' show accountJson, entryJson, lineJson;
import 'support.dart';

const _add = 'POST /scheduled-items';
const _change = 'PATCH /scheduled-items/rent';
const _preview = 'POST /scheduled-items/preview';
const _card = (accountId: 'visa', firstDay: '2027-01-12', title: 'شراء بالتقسيط', done: 'تمت إضافة القسط');

void main() {
  Future<ScheduledHarness> add(WidgetTester tester, {ScheduledHarness? h, String? kind, bool small = false}) async {
    final harness = h ?? ScheduledHarness();
    await harness.start(tester, addScheduled, small: small);
    if (kind != null) await tapKey(tester, 'kind-$kind');
    return harness;
  }

  Future<ScheduledHarness> edit(WidgetTester tester, ScheduledHarness h) async {
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-edit');
    return h;
  }

  Future<void> settled(WidgetTester tester) async {
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
  }

  TextField field(WidgetTester tester, String key) =>
      tester.widget(find.descendant(of: byKey(key), matching: find.byType(TextField)));
  bool fits(WidgetTester tester, String key) => tester.getRect(byKey(key)).top < 700;

  testWidgets('a loan: what was borrowed, the interest and every payment', (tester) async {
    final h = await add(tester, kind: 'loan');
    // It has categories of its own, and ends with its last payment.
    expect(byKey('scheduled-category'), findsNothing);
    h.preview = planPreviewJson([
      for (var at = 1; at <= 12; at++) (at, '2027-${'$at'.padLeft(2, '0')}-22', 110000, 100000, 10000),
    ]);
    await tapKey(tester, 'scheduled-save');
    expect(h.api.sent(_add), isEmpty);
    await scrollTo(tester, byKey('plan-rate'));
    expect(inside('plan-rate', t('scheduled.plan.missing.rate')), findsOneWidget);
    // What is corrected is red no more.
    await fill(tester, 'plan-rate', '١٨٫٥٠');
    expect(inside('plan-rate', t('scheduled.plan.missing.rate')), findsNothing);
    await fill(tester, 'scheduled-title', 'قرض السيارة');
    await fill(tester, 'plan-principal EGP', '12000');
    await tapKey(tester, 'method-flat');
    await fill(tester, 'plan-count', '12');
    expect(byKey('plan-waits'), findsOneWidget);
    await settled(tester);
    expect(h.api.lastBody(_preview), {
      'frequency': 'monthly',
      'interval': 1,
      'starts_on': today,
      'ends_on': null,
      'total_occurrences': 12,
      'kind': 'loan',
      'direction': 'outflow',
      'loan': {'principal': money(1200000), 'annual_rate': '18.5', 'method': 'flat'},
      'paid_before': 0,
    });
    await scrollTo(tester, byKey('sum-interest'));
    expect(inside('sum-total_outflow', '13,200'), findsOneWidget);
    expect(inside('sum-interest', '1,200'), findsOneWidget);
    await scrollTo(tester, byKey('payment-6'));
    expect(byKey('payment-7'), findsNothing);
    await tapKey(tester, 'plan-all');
    await scrollTo(tester, byKey('payment-12'));
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody(_add);
    expect(body['kind'], 'loan');
    expect(body['loan'], {'principal': money(1200000), 'annual_rate': '18.5', 'method': 'flat'});
    expect(body['schedule'], containsPair('total_occurrences', 12));
    // The API refuses what does not belong to it.
    expect(body.keys, isNot(anyElement(isIn(['amount', 'category_id', 'turn', 'fee']))));
    expect(find.byType(ScheduledItemScreen), findsOneWidget);
  });

  testWidgets('lent money comes back in', (tester) async {
    final h = await add(tester, kind: 'loan');
    await tapKey(tester, 'way-inflow');
    expect(find.text(t('scheduled.plan.principal.inflow')), findsOneWidget);
    expect(find.text(t('scheduled.form.account.inflow')), findsOneWidget);
    await fill(tester, 'scheduled-title', 'سلفة');
    await fill(tester, 'plan-principal EGP', '1000');
    await fill(tester, 'plan-rate', '0');
    await fill(tester, 'plan-count', '4');
    await fill(tester, 'plan-before', '4');
    await tapKey(tester, 'scheduled-save');
    expect(inside('plan-before', t('scheduled.plan.missing.before')), findsOneWidget);
    await fill(tester, 'plan-before', '1');
    await scrollTo(tester, byKey('scheduled-day'));
    expect(inside('scheduled-day', t('scheduled.plan.next_payment')), findsOneWidget);
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody(_add);
    expect((body['direction'], body['paid_before']), ('inflow', 1));
    expect(body['schedule'], containsPair('total_occurrences', 3));
  });

  testWidgets('the payment follows from the price, until somebody writes what is asked for', (tester) async {
    final h = await add(tester, kind: 'installment');
    await fill(tester, 'scheduled-title', 'الثلاجة');
    await fill(tester, 'plan-price EGP', '10000');
    await fill(tester, 'plan-count', '12');
    await scrollTo(tester, byKey('scheduled-amount EGP 1'));
    expect(field(tester, 'scheduled-amount EGP 1').controller!.text, '833.33');
    await fill(tester, 'plan-count', '10');
    await scrollTo(tester, byKey('scheduled-amount EGP 2'));
    expect(field(tester, 'scheduled-amount EGP 2').controller!.text, '1,000');
    await fill(tester, 'scheduled-amount EGP 2', '1100');
    await fill(tester, 'plan-count', '8');
    await scrollTo(tester, byKey('scheduled-amount EGP 2'));
    h.preview = planPreviewJson([for (var at = 1; at <= 8; at++) (at, '2027-0$at-22', 110000, null, null)]);
    await fill(tester, 'plan-before', '0');
    await settled(tester);
    // The price is only for the person: the API has no place for it.
    expect(h.api.lastBody(_preview).keys, isNot(contains('price')));
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody(_add);
    expect(body['kind'], 'installment');
    expect(body['amount'], money(110000));
    expect(body.containsKey('fee'), isFalse);
  });

  testWidgets('more than the price is said', (tester) async {
    final h = ScheduledHarness()
      ..preview = planPreviewJson([for (var at = 1; at <= 4; at++) (at, '2027-0$at-22', 30000, null, null)]);
    await add(tester, h: h, kind: 'installment');
    await fill(tester, 'plan-price EGP', '1000');
    await fill(tester, 'plan-count', '4');
    await settled(tester);
    await scrollTo(tester, byKey('plan-sums'));
    expect(inside('sum-above', '200'), findsOneWidget);
  });

  testWidgets("a gam'eya has turns, and the whole amount comes on one of them", (tester) async {
    final h = ScheduledHarness();
    h.preview = planPreviewJson(
      [for (var at = 1; at <= 3; at++) (at, '2027-0$at-22', 100000, null, null)],
      turnOn: '2027-02-22',
      payout: 300000,
    );
    await add(tester, h: h, kind: 'gameya');
    expect(field(tester, 'scheduled-title').controller!.text, t('scheduled.kinds.gameya'));
    await fill(tester, 'scheduled-amount EGP 0', '1000');
    await fill(tester, 'plan-count', '3');
    await fill(tester, 'plan-turn', '4');
    await tapKey(tester, 'scheduled-save');
    expect(inside('plan-turn', t('scheduled.plan.missing.turn')), findsOneWidget);
    await fill(tester, 'plan-turn', '2');
    await settled(tester);
    await scrollTo(tester, byKey('payment-2-turn'));
    expect(inside('payment-2-turn', '+3,000'), findsOneWidget);
    expect(inside('sum-payout', '22 فبراير 2027'), findsOneWidget);
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody(_add);
    expect((body['turn'], body.containsKey('category_id')), (2, false));
    expect(body['amount'], money(100000));
  });

  testWidgets('on a credit card they are instalments of the card, with the fee of the bank', (tester) async {
    final h = await add(tester, kind: 'installment');
    expect(byKey('scheduled-fee EGP 0'), findsNothing);
    await tapKey(tester, 'scheduled-account');
    await tapText(tester, 'بطاقة المشتريات');
    await fill(tester, 'scheduled-title', 'الثلاجة');
    await fill(tester, 'plan-count', '6');
    await fill(tester, 'scheduled-amount EGP 0', '500');
    await fill(tester, 'scheduled-fee EGP 0', '1.234');
    await tapKey(tester, 'scheduled-save');
    expect(h.api.sent(_add), isEmpty);
    await fill(tester, 'scheduled-fee EGP 0', '100');
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody(_add);
    expect((body['kind'], body['account_id']), ('card_installment', 'visa'));
    expect(body['fee'], money(10000));
    // Once the first payment is made there is no fee to come.
    expect(body['paid_before'], 0);
  });

  testWidgets('a fee that could not be read is no mistake once it is not asked', (tester) async {
    final h = await add(tester, kind: 'installment');
    await tapKey(tester, 'scheduled-account');
    await tapText(tester, 'بطاقة المشتريات');
    await fill(tester, 'scheduled-title', 'الثلاجة');
    await fill(tester, 'plan-count', '6');
    await fill(tester, 'scheduled-amount EGP 0', '500');
    await fill(tester, 'scheduled-fee EGP 0', '1.234');
    await fill(tester, 'plan-before', '2');
    expect(byKey('scheduled-fee EGP 0'), findsNothing);
    await fill(tester, 'plan-before', '0');
    await tapKey(tester, 'scheduled-save');
    expect(h.api.lastBody(_add)['paid_before'], 0);
  });

  testWidgets('from a card neither the kind nor the account is asked, and a purchase takes the place of an amount', (
    tester,
  ) async {
    final visa = {'id': 'visa', 'name': 'بطاقة المشتريات', 'type': 'credit_card'};
    final h = ScheduledHarness();
    h.entries = [
      entryJson('tv', account: visa, amount: 1200000, description: 'تلفاز', day: '2026-12-10'),
      entryJson(
        'work',
        account: visa,
        amount: 900000,
        description: 'مكتب',
        lines: [lineJson('l', 900000, project: 'p1')],
      ),
      {...entryJson('auto', account: visa, description: 'قسط آخر'), 'source': 'scheduled'},
      entryJson('fixed', account: visa, description: 'ثابتة', allows: {'void': false}),
    ];
    await h.start(tester, (context) => addCardInstalments(context, _card));
    expect(find.text('شراء بالتقسيط'), findsOneWidget);
    expect(byKey('kind-loan'), findsNothing);
    expect(byKey('scheduled-account'), findsNothing);
    expect(byKey('scheduled-often'), findsNothing);
    await tapKey(tester, 'purchase-there');
    expect(find.text(t('scheduled.plan.purchase.what_happens')), findsOneWidget);
    await fill(tester, 'plan-count', '12');
    await tapKey(tester, 'scheduled-save');
    expect(h.api.sent(_add), isEmpty);
    await tapKey(tester, 'plan-purchase');
    for (final other in ['مكتب', 'قسط آخر', 'ثابتة']) {
      expect(find.text(other), findsNothing);
    }
    await tapText(tester, 'تلفاز');
    await scrollTo(tester, byKey('scheduled-title'));
    expect(field(tester, 'scheduled-title').controller!.text, 'تلفاز');
    await settled(tester);
    expect(h.api.lastBody(_preview), containsPair('purchase_id', 'tv'));
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody(_add);
    expect((body['purchase_id'], body['kind'], body['posting_mode']), ('tv', 'card_installment', 'auto'));
    expect(body['schedule'], containsPair('starts_on', '2027-01-12'));
    // Its category and contact are taken over where none are sent.
    expect(body.keys, isNot(anyElement(isIn(['amount', 'category_id', 'contact_id']))));
    expect(find.text('تمت إضافة القسط'), findsOneWidget);
    expect(find.byType(ScheduledItemScreen), findsNothing);
  });

  testWidgets('why there are no such payments is said, and another problem is brought into view', (tester) async {
    final h = ScheduledHarness();
    h.api.on(
      _preview,
      (_) => FakeApi.error(422, 'validation_failed', '', {
        'fields': {
          'loan.annual_rate': ['الفائدة أعلى من أن تُسدد.'],
        },
      }),
    );
    await add(tester, h: h, kind: 'loan');
    await fill(tester, 'scheduled-title', 'قرض');
    await fill(tester, 'plan-principal EGP', '1000');
    await fill(tester, 'plan-rate', '900');
    await fill(tester, 'plan-count', '600');
    await settled(tester);
    await scrollTo(tester, byKey('plan-refusal'));
    expect(inside('plan-refusal', 'الفائدة أعلى'), findsOneWidget);
    h.api.on(
      _add,
      (_) => FakeApi.error(422, 'validation_failed', '', {
        'fields': {
          'loan.principal.amount': ['المبلغ أكبر مما نقبل.'],
        },
      }),
    );
    await tapKey(tester, 'scheduled-save');
    expect(find.text('المبلغ أكبر مما نقبل.').hitTestable(), findsOneWidget);
    expect(fits(tester, 'plan-principal EGP'), isTrue);
  });

  testWidgets('another currency asks for the amounts again', (tester) async {
    await add(tester, kind: 'loan');
    await fill(tester, 'plan-principal EGP', '1000');
    await tapKey(tester, 'scheduled-account');
    await tapText(tester, 'توفير بالدولار');
    await scrollTo(tester, byKey('asks-again'));
    expect(field(tester, 'plan-principal USD').controller!.text, isEmpty);
  });

  group('a change', () {
    Map<String, dynamic> instalments({bool fixed = false}) =>
        planJson(count: 12, paid: 0, total: 1000000, left: 1000000, settle: 1000000, fixed: fixed);

    testWidgets('keeps the days of terms nobody touched, and shows the last payment with the rest', (tester) async {
      final h = ScheduledHarness();
      h.isPlan(
        'installment',
        'الثلاجة',
        instalments(),
        amount: 83333,
        schedule: {'total_occurrences': null, 'ends_on': '2027-12-05'},
      );
      h.preview = planPreviewJson([
        for (var at = 1; at <= 12; at++) (at, '2027-${'$at'.padLeft(2, '0')}-01', 83333, null, null),
      ]);
      await edit(tester, h);
      expect(byKey('kind-installment'), findsNothing);
      await settled(tester);
      await scrollTo(tester, byKey('plan-all'));
      expect(inside('sum-total_outflow', '10,000'), findsOneWidget);
      await tapKey(tester, 'plan-all');
      await scrollTo(tester, byKey('payment-12'));
      expect(inside('payment-12', '833.37'), findsOneWidget);
      await fill(tester, 'scheduled-title', 'ثلاجة البيت');
      await tapKey(tester, 'scheduled-save');
      expect(h.api.lastBody(_change), {'title': 'ثلاجة البيت'});
    });

    testWidgets('of how many there are sends the amount too', (tester) async {
      final h = ScheduledHarness();
      h.isPlan('installment', 'الثلاجة', instalments(), amount: 83333, schedule: {'total_occurrences': 12});
      await edit(tester, h);
      await fill(tester, 'plan-count', '10');
      await tapKey(tester, 'scheduled-save');
      final body = h.api.lastBody(_change);
      expect(body.keys, unorderedEquals(['amount', 'schedule']));
      expect(body['schedule'], containsPair('total_occurrences', 10));
    });

    testWidgets('of a loan leaves out what is the same', (tester) async {
      final h = ScheduledHarness();
      h.isPlan(
        'loan',
        'قرض',
        planJson(
          count: 12,
          paid: 0,
          total: 1200000,
          left: 1200000,
          settle: 1200000,
          fixed: false,
          loan: {'principal': money(1200000), 'annual_rate': '18.5000', 'method': 'reducing'},
        ),
        schedule: {'total_occurrences': 12},
      );
      await edit(tester, h);
      await fill(tester, 'plan-rate', '18.50');
      await tapKey(tester, 'scheduled-save');
      expect(h.api.sent(_change), isEmpty);
    });

    testWidgets('of fixed terms shows them and sends none', (tester) async {
      final h = ScheduledHarness();
      h.isPlan('card_installment', 'تلفاز', planJson(total: 1200000, left: 900000, settle: 910000, fee: 10000));
      await edit(tester, h);
      expect(byKey('terms-fixed'), findsOneWidget);
      expect(byKey('plan-count'), findsNothing);
      expect(byKey('scheduled-day'), findsNothing);
      await scrollTo(tester, byKey('term-fee'));
      expect(inside('term-total_parts', '12,000'), findsOneWidget);
      // The terms keep their currency.
      await tapKey(tester, 'scheduled-account');
      await tapText(tester, 'توفير بالدولار');
      await tapKey(tester, 'scheduled-save');
      expect(inside('scheduled-account', 'EGP'), findsOneWidget);
      await tapKey(tester, 'scheduled-account');
      await tapText(tester, 'نقدية البيت');
      await tapKey(tester, 'mode-auto');
      await tapKey(tester, 'scheduled-save');
      expect(h.api.lastBody(_change), {'account_id': 'cash', 'posting_mode': 'auto'});
    });

    testWidgets('keeps hidden amounts hidden', (tester) async {
      final h = ScheduledHarness()..hideBalances();
      h.isPlan('installment', 'الثلاجة', instalments(), amount: 83333);
      await edit(tester, h);
      expect(byKey('scheduled-amount-hidden'), findsOneWidget);
      await tapKey(tester, 'scheduled-amount-hidden');
      expect(byKey('scheduled-amount EGP 0'), findsOneWidget);
    });
  });

  for (final language in ['ar', 'en']) {
    for (final kind in ['loan', 'installment', 'gameya']) {
      testWidgets('$kind fits a small phone with large text ($language)', (tester) async {
        final h = ScheduledHarness(language: language);
        h.places = [...h.places, accountJson('long', 'A bank account with a rather long name for a small phone')];
        h.preview = planPreviewJson(
          [for (var at = 1; at <= 9; at++) (at, '2027-0$at-22', 1234567890, 1200000000, 34567890)],
          count: 60,
          turnOn: '2027-02-22',
          payout: 11111111010,
        );
        await add(tester, h: h, kind: kind, small: true);
        if (kind == 'loan') {
          await fill(tester, 'plan-principal EGP', '123456789');
          await fill(tester, 'plan-rate', '18.5');
        } else {
          await fill(tester, 'scheduled-amount EGP 0', '12345678.90');
        }
        await fill(tester, 'plan-count', '60');
        if (kind == 'gameya') await fill(tester, 'plan-turn', '2');
        await settled(tester);
        await tapKey(tester, 'plan-all');
        await scrollTo(tester, byKey('scheduled-save'));
        expect(tester.takeException(), isNull);
      });
    }
  }
}
