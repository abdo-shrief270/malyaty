import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/credit_cards/credit_cards_feature.dart';
import 'package:malyaty/features/scheduled/scheduled_feature.dart' show openScheduled;
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

void main() {
  Future<CardHarness> open(WidgetTester tester, {CardHarness? h, String id = 'visa', bool small = false}) async {
    final harness = h ?? CardHarness();
    await harness.start(tester, (context) => openCard(context, id), small: small);
    return harness;
  }

  testWidgets('says what is to pay and by when, the limit, and what stands on the card', (tester) async {
    final h = await open(tester);
    expect(find.text(t('cards.pay.by', params: {'date': '25 ديسمبر'})), findsOneWidget);
    expect(inside('card-due', '6,900'), findsOneWidget);
    expect(inside('card-due', 'بعد 3 أيام. الحد الأدنى للسداد'), findsOneWidget);
    expect(inside('card-bank', '4417'), findsOneWidget);
    expect(inside('limit-used', '8,400'), findsOneWidget);
    expect(inside('limit-kept', '18,000'), findsOneWidget);
    expect(inside('limit-available', '23,600'), findsOneWidget);
    await scrollTo(tester, byKey('instalment-tv'));
    expect(inside('instalment-tv', '2,000'), findsOneWidget);
    expect(inside('instalment-tv', 'سبتمبر 2027'), findsOneWidget);
    await scrollTo(tester, byKey('statement-st-oct'));
    expect(inside('statement-st-dec', t('cards.statements.states.open')), findsOneWidget);
    expect(inside('statement-st-nov', 'سُددت 22 نوفمبر'), findsOneWidget);
    await scrollTo(tester, byKey('spent-market'));
    expect(inside('card-spent', '1,500'), findsOneWidget);
    expect(h.api.sent('GET /transactions').last.url.queryParameters, {
      'limit': '5',
      'filter[account_id]': 'visa',
      'filter[direction]': 'out',
      'filter[status]': 'posted',
      'filter[occurred_on][from]': '2026-12-13',
    });
    await scrollTo(tester, byKey('card-cashback'));
    await scrollTo(tester, byKey('reward-r1'));
    expect(inside('reward-r1', '50'), findsOneWidget);
    // No form is filled for it, so the card is asked for once.
    expect(h.api.sent('GET /cards'), hasLength(1));
    expect(h.api.sent('GET /accounts/visa/card'), isEmpty);
  });

  testWidgets('late, with the least paid, and with nothing to pay', (tester) async {
    final h = CardHarness()..cards = [cardJson('visa', 'بطاقة', toPay: (690000, 0, '2026-12-20', -2), overdue: 690000)];
    await open(tester, h: h);
    expect(find.text(t('cards.pay.was_due', params: {'date': '20 ديسمبر'})), findsOneWidget);
    expect(find.text('متأخر يومين. دفعت الحد الأدنى بالفعل'), findsOneWidget);
    expect(byKey('card-late'), findsNothing);
    h.cards = [cardJson('visa', 'بطاقة', overdue: 100000)];
    h.container.read(cardChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(inside('card-late', '1,000'), findsOneWidget);
    h.cards = [cardJson('visa', 'بطاقة', toPay: null)];
    h.container.read(cardChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('cards.pay.nothing')), findsOneWidget);
    expect(inside('card-due', '12 يناير'), findsOneWidget);
  });

  testWidgets('a limit that is passed is said without a minus', (tester) async {
    final h = CardHarness()..cards = [cardJson('visa', 'بطاقة', used: 4000000, kept: 1800000)];
    await open(tester, h: h);
    expect(byKey('limit-available'), findsNothing);
    expect(inside('limit-passed', '8,000'), findsOneWidget);
    expect(inside('limit-passed', '-'), findsNothing);
  });

  testWidgets('an older statement that was not paid is in the next one', (tester) async {
    final h = CardHarness();
    h.statements = [
      statementJson('a', '2026-12-12', '2026-12-25', 690000, status: 'partial', left: 200000),
      statementJson('b', '2026-11-12', '2026-11-25', 525000, status: 'overdue'),
      statementJson('c', '2026-10-12', '2026-10-25', -5000),
      for (var at = 0; at < 6; at++) statementJson('m$at', '2026-0${9 - at}-12', '2026-0${9 - at}-25', 1000),
    ];
    await open(tester, h: h);
    await scrollTo(tester, byKey('statement-c'));
    expect(inside('statement-a', '2,000'), findsOneWidget);
    expect(inside('statement-b', t('cards.statements.in_next')), findsOneWidget);
    expect(inside('statement-c', t('cards.statements.nothing')), findsOneWidget);
    expect(inside('statement-c', '-'), findsNothing);
    await tapVisible(tester, byKey('feed-more'));
    await scrollTo(tester, byKey('statement-m5'));
  });

  testWidgets('without what the bank agreed on it asks for that first', (tester) async {
    final h = CardHarness()..cards = [cardJson('plain', 'بطاقة جديدة', plain: true)];
    await open(tester, h: h, id: 'plain');
    expect(inside('card-used', '8,400'), findsOneWidget);
    expect(byKey('card-limit'), findsNothing);
    expect(byKey('card-statements'), findsNothing);
    await tapKey(tester, 'card-set-up');
    await fill(tester, 'settings-limit', '50000');
    await fill(tester, 'settings-statement_day', '12');
    await fill(tester, 'settings-due_day', '25');
    await tapKey(tester, 'settings-save');
    expect(h.api.lastBody('PUT /accounts/plain/card'), {
      'limit': money(5000000),
      'statement_day': 12,
      'due_day': 25,
      'min_payment_percent': '5',
      'monthly_interest_rate': '0',
      'annual_fee': money(0),
      'annual_fee_month': null,
      'late_fee': money(0),
      'cash_advance_fee_percent': '0',
      'reward_type': 'none',
      'reward_rate': '0',
    });
    expect(byKey('card-limit'), findsOneWidget);
    expect(byKey('card-rewards'), findsNothing);
  });

  testWidgets('a viewer sees everything and is offered nothing', (tester) async {
    final h = CardHarness(permissions: cardViewerRights)..suggestions = [suggestionJson('late_fee', 15000)];
    await open(tester, h: h);
    for (final action in ['card-pay', 'card-buy', 'card-settings', 'card-suggestions', 'remove-r1']) {
      expect(byKey(action), findsNothing, reason: action);
    }
    expect(h.api.sent('GET /accounts/visa/card/suggestions'), isEmpty);
    await scrollTo(tester, byKey('reward-r1'));
    expect(find.text(t('cards.rewards.add')), findsNothing);
    h.cards = [cardJson('visa', 'بطاقة', plain: true, can: false)];
    h.container.read(cardChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('cards.settings.ask')), findsOneWidget);
    expect(byKey('card-set-up'), findsNothing);
  });

  testWidgets('without the neighbours the card stands for itself', (tester) async {
    final h = CardHarness(permissions: ['credit_cards.view', 'credit_cards.manage', 'accounts.view']);
    await open(tester, h: h);
    await scrollTo(tester, byKey('card-spent'));
    expect(byKey('spent-market'), findsNothing);
    expect(byKey('card-instalments'), findsNothing);
    expect(byKey('card-buy'), findsNothing);
    expect(h.api.sent('GET /scheduled-items'), isEmpty);
    expect(h.api.sent('GET /transactions'), isEmpty);
  });

  testWidgets('one in the archive is shown, with the way to its account', (tester) async {
    final h = CardHarness();
    h.cards = [...h.cards, cardJson('old', 'بطاقة قديمة', archived: true)];
    await open(tester, h: h, id: 'old');
    expect(byKey('card-archived'), findsOneWidget);
    expect(find.text(t('cards.to_account')), findsOneWidget);
    expect(byKey('card-pay'), findsNothing);
    await scrollTo(tester, byKey('card-statements'));
    expect(byKey('card-settings'), findsNothing);
  });

  testWidgets('one that is gone says so, also when that happens while it is open', (tester) async {
    final h = await open(tester);
    h.cards = [];
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('cards.gone')), findsOneWidget);
    expect(byKey('card-pay'), findsNothing);
  });

  testWidgets('paying it is a transfer to it with what is to pay', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'card-pay');
    expect(inside('entry-about', '6,900'), findsOneWidget);
    expect(inside('entry-about', '345'), findsOneWidget);
    final before = h.api.sent('GET /cards').length;
    await tapKey(tester, 'entry-save');
    final body = h.api.lastBody('POST /transactions/transfer');
    expect((body['to_account_id'], (body['amount'] as Map)['amount']), ('visa', 690000));
    // The card follows the transaction.
    expect(h.api.sent('GET /cards').length, greaterThan(before));
  });

  testWidgets('with no other account there is nothing to pay it from', (tester) async {
    final h = CardHarness();
    h.places = [
      for (final place in h.places)
        if (place['id'] == 'visa') place,
    ];
    await open(tester, h: h);
    await tapKey(tester, 'card-pay');
    expect(find.text(t('cards.pay.no_account')), findsOneWidget);
    expect(find.text(t('accounts.add')), findsOneWidget);
    expect(byKey('entry-save'), findsNothing);
  });

  testWidgets('a purchase in instalments starts on the day of the next statement', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'card-buy');
    await fill(tester, 'scheduled-title', 'ثلاجة');
    await fill(tester, 'plan-price EGP', '12000');
    await fill(tester, 'plan-count', '12');
    await tapKey(tester, 'scheduled-save');
    final body = h.api.lastBody('POST /scheduled-items');
    expect((body['kind'], body['account_id']), ('card_installment', 'visa'));
    expect((body['schedule'] as Map)['starts_on'], '2027-01-12');
    expect(find.text(t('cards.instalments.added')), findsOneWidget);
  });

  testWidgets('the instalments lead to their page, and the ones that are paid off are left out', (tester) async {
    final h = CardHarness();
    h.items = [
      {...h.items.first, 'id': 'done', 'title': 'غسالة', 'status': 'completed'},
      ...h.items,
    ];
    h.changeItem('tv', {'status': 'paused'});
    await open(tester, h: h);
    await scrollTo(tester, byKey('instalment-tv'));
    expect(byKey('instalment-done'), findsNothing);
    expect(inside('instalment-tv', t('cards.instalments.paused')), findsOneWidget);
    await tapKey(tester, 'instalment-tv');
    expect(byKey('item-progress'), findsOneWidget);
  });

  testWidgets('offline it shows the last answer and says so, until the next one comes', (tester) async {
    final before = await open(tester);
    await tester.pumpWidget(const SizedBox());
    final h = CardHarness();
    h.prefs.values.addAll(before.prefs.values);
    h.now = h.now.add(const Duration(days: 1));
    h.api.fails('GET /cards', 503, 'unavailable');
    await open(tester, h: h);
    expect(find.text(t('home.offline')), findsOneWidget);
    // Counted from today: the answer is from another day.
    expect(inside('card-due', 'بعد يومين'), findsOneWidget);
    // Nothing is done with an old answer.
    expect(byKey('card-pay'), findsNothing);
    h.api.json('GET /cards', {'data': h.cards});
    await tapText(tester, t('common.try_again'));
    expect(byKey('card-pay'), findsOneWidget);
    expect(find.text(t('home.offline')), findsNothing);
  });

  testWidgets('it does not come, and comes again', (tester) async {
    final h = CardHarness();
    h.api.fails('GET /cards', 500, 'server_error');
    await open(tester, h: h);
    expect(find.text(t('common.try_again')), findsOneWidget);
    h.api.json('GET /cards', {'data': h.cards});
    await tapText(tester, t('common.try_again'));
    expect(byKey('card-due'), findsOneWidget);
    h.api.fails('GET /cards', 403, 'forbidden');
    h.container.read(cardChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('card-due'), findsNothing);
  });

  testWidgets('another workspace closes it', (tester) async {
    final h = await open(tester);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('card-due'), findsNothing);
  });

  testWidgets('hidden amounts are hidden everywhere on it', (tester) async {
    final h = CardHarness()
      ..hideBalances()
      ..suggestions = [suggestionJson('late_fee', 15000)];
    await open(tester, h: h);
    for (final amount in ['6,900', '345', '8,400', '18,000', '150']) {
      expect(find.textContaining(amount, findRichText: true), findsNothing, reason: amount);
    }
    await scrollTo(tester, byKey('reward-r1'));
    expect(find.textContaining('1,500', findRichText: true), findsNothing);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('fits a small phone with large text ($language)', (tester) async {
      final h = CardHarness(language: language)
        ..cards = [
          cardJson(
            'visa',
            'A credit card with a rather long name for a phone',
            bank: 'The National Bank of Somewhere',
            private: true,
            used: 123456789012,
            kept: 98765432100,
            settings: settingsJson(limit: 100000000000),
            toPay: (123456789012, 6172839450, '2026-12-20', -2),
          ),
        ]
        ..suggestions = [
          for (final kind in ['late_fee', 'interest', 'annual_fee']) suggestionJson(kind, 123456789),
        ];
      await open(tester, h: h, small: true);
      await scrollTo(tester, byKey('card-settings'));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the page of what repeats is not changed by it', (tester) async {
    final h = CardHarness();
    await h.start(tester, openScheduled);
    expect(find.byType(Scaffold), findsWidgets);
  });
}
