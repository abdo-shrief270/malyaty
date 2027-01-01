import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;

import 'support.dart';

const _settle = 'POST /scheduled-items/rent/early-settle';

void main() {
  ScheduledHarness loan({
    List<String>? permissions,
    String language = 'ar',
    String direction = 'outflow',
    Map<String, dynamic>? account,
  }) {
    final h = permissions == null
        ? ScheduledHarness(language: language)
        : ScheduledHarness(language: language, permissions: permissions);
    h.isPlan(
      'loan',
      'قرض السيارة',
      planJson(
        total: 1200000,
        left: 900000,
        settle: 920000,
        loan: {'principal': money(1200000), 'annual_rate': '18.5', 'method': 'reducing'},
      ),
      amount: 110000,
      direction: direction,
      account: account,
    );
    return h;
  }

  void part(ScheduledHarness h, String id, int principal, int interest) =>
      h.changeDay(id, {'principal': money(principal), 'interest': money(interest)});

  testWidgets('a loan says what is left, how far it is and its terms', (tester) async {
    final h = loan();
    part(h, 'rent-jan', 100000, 10000);
    await h.openItem(tester, 'rent');
    expect(find.text(t('scheduled.plan.still.loan_out')), findsOneWidget);
    expect(find.textContaining('9,000', findRichText: true), findsWidgets);
    expect(inside('item-progress', '3'), findsOneWidget);
    expect(byKey('item-edit'), findsOneWidget);
    await scrollTo(tester, byKey('term-rate'));
    expect(inside('term-rate', '18.5'), findsOneWidget);
    expect(inside('term-total_loan_out', '12,000'), findsOneWidget);
    await scrollTo(tester, byKey('day-rent-jan'));
    expect(inside('day-rent-jan', t('scheduled.plan.with_interest').split('{').first), findsOneWidget);
  });

  testWidgets('the rest is paid at once with what it costs today', (tester) async {
    final h = loan();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-settle');
    // What is no part of the debt is said.
    expect(inside('settle-sheet', '9,200'), findsWidgets);
    await tapKey(tester, 'settle-save');
    // The amount is always the one that was on the screen, and the day is the workspace's.
    expect(h.api.lastBody(_settle), {'amount': money(920000)});
    expect(find.text(t('scheduled.settle.done.outflow')), findsOneWidget);
    expect(byKey('settle-sheet'), findsNothing);
    expect(byKey('item-settle'), findsNothing);
    expect(inside('item-status', t('scheduled.status_text.completed')), findsOneWidget);
  });

  testWidgets('another amount, account and day are sent, and another currency cannot pay it', (tester) async {
    final h = loan();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-settle');
    await tapKey(tester, 'settle-account');
    await tapText(tester, 'توفير بالدولار');
    await tapKey(tester, 'settle-save');
    expect(h.api.sent(_settle), isEmpty);
    expect(inside('settle-account', 'EGP'), findsOneWidget);
    await tapKey(tester, 'settle-account');
    await tapText(tester, 'نقدية البيت');
    await fill(tester, 'settle-amount', '9100');
    await tapKey(tester, 'settle-day');
    await tapText(tester, '3');
    await tapText(tester, 'حسنًا');
    await tapKey(tester, 'settle-save');
    expect(h.api.lastBody(_settle), {'amount': money(910000), 'account_id': 'cash', 'occurred_on': '2026-12-03'});
  });

  testWidgets('a lost answer is said until it is known, and the next try is the same one', (tester) async {
    final h = loan();
    h.api.on(_settle, (_) => throw http.ClientException('lost'));
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-settle');
    await tapKey(tester, 'settle-save');
    expect(byKey('settle-unsure'), findsOneWidget);
    h.api.on(_settle, (_) => FakeApi.error(429, 'rate_limited', 'Slow down.'));
    await tapKey(tester, 'settle-save');
    expect(byKey('settle-unsure'), findsOneWidget);
    h.api.on(_settle, (_) => FakeApi.jsonResponse({'data': h.itemOf('rent')}));
    await tapKey(tester, 'settle-save');
    final tries = h.api.sent(_settle);
    expect(tries, hasLength(3));
    expect({for (final one in tries) one.headers['Idempotency-Key']}, hasLength(1));
    expect(byKey('settle-sheet'), findsNothing);
  });

  testWidgets('somebody else settled first', (tester) async {
    final h = loan();
    h.api.on(_settle, (_) => FakeApi.error(409, 'nothing_to_settle', 'Nothing is left.'));
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-settle');
    final before = h.api.sent('GET /scheduled-items/rent').length;
    await tapKey(tester, 'settle-save');
    expect(byKey('settle-sheet'), findsNothing);
    expect(h.api.sent('GET /scheduled-items/rent').length, greaterThan(before));
  });

  testWidgets('an answer that comes late says nothing in another workspace', (tester) async {
    final h = loan();
    final answer = Completer<http.Response>();
    h.api.on(_settle, (_) => answer.future);
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-settle');
    await tester.tap(byKey('settle-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    answer.complete(FakeApi.jsonResponse({'data': h.itemOf('rent')}));
    await tester.pumpAndSettle();
    expect(find.text(t('scheduled.settle.done.outflow')), findsNothing);
    expect(byKey('settle-sheet'), findsNothing);
  });

  testWidgets('typed changes are not lost without a question', (tester) async {
    final h = loan();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-settle');
    await fill(tester, 'settle-amount', '9100');
    await tapKey(tester, 'settle-cancel');
    expect(find.text(t('leave.title')), findsOneWidget);
  });

  testWidgets('hidden amounts stay hidden in it', (tester) async {
    final h = loan()..hideBalances();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-settle');
    expect(byKey('settle-amount'), findsNothing);
    expect(find.textContaining('9,200', findRichText: true), findsNothing);
    await tapKey(tester, 'settle-save');
    expect(h.api.lastBody(_settle), {'amount': money(920000)});
  });

  testWidgets('a viewer sees the terms and nothing to do', (tester) async {
    final h = loan(permissions: viewerRights);
    await h.openItem(tester, 'rent');
    expect(byKey('item-progress'), findsOneWidget);
    for (final action in ['item-settle', 'item-edit', 'confirm-rent-jan']) {
      expect(byKey(action), findsNothing, reason: action);
    }
  });

  testWidgets('no less than the part of the debt can be paid', (tester) async {
    final h = loan();
    part(h, 'rent-jan', 100000, 10000);
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'confirm-rent-jan');
    await fill(tester, 'answer-amount EGP', '999');
    await tapKey(tester, 'answer-save');
    expect(h.api.sent('POST /scheduled-occurrences/rent-jan/confirm'), isEmpty);
    expect(inside('answer-sheet', '1,000'), findsWidgets);
    await fill(tester, 'answer-amount EGP', '1050');
    await tapKey(tester, 'answer-save');
    expect(h.api.lastBody('POST /scheduled-occurrences/rent-jan/confirm'), {'amount': money(105000)});
  });

  testWidgets("on the turn of a gam'eya both its payment and the whole amount are recorded", (tester) async {
    final h = ScheduledHarness();
    h.isPlan(
      'gameya',
      'جمعية العائلة',
      planJson(
        count: 10,
        total: 1000000,
        left: 700000,
        gameya: {'turn': 4, 'turn_on': '2027-01-01', 'payout': money(1000000)},
      ),
    );
    h.days = [
      h.days.first,
      dayJson('rent-turn', {...h.itemOf('rent'), 'direction': 'inflow', 'amount': money(1000000)}, '2027-01-01'),
      ...h.days.skip(1),
    ];
    await h.openItem(tester, 'rent');
    expect(byKey('item-settle'), findsNothing);
    await scrollTo(tester, byKey('term-payout'));
    expect(inside('term-turn', '1 يناير 2027'), findsOneWidget);
    await scrollTo(tester, byKey('confirm-rent-turn'));
    expect(byKey('confirm-rent-jan'), findsOneWidget);
    expect(inside('day-rent-turn', '+10,000'), findsOneWidget);
    await tapKey(tester, 'confirm-rent-turn');
    expect(
      find.text(t('scheduled.confirm.inflow.title', params: {'title': '\u2068جمعية العائلة\u2069'})),
      findsOneWidget,
    );
  });

  testWidgets('what was paid with the rest says so', (tester) async {
    final h = loan();
    h.changeDay('rent-jan', {
      'status': 'skipped',
      'settled_early': true,
      'can': {'confirm': false, 'skip': false, 'reopen': false},
    });
    await h.openItem(tester, 'rent');
    await scrollTo(tester, byKey('day-rent-jan'));
    expect(inside('day-rent-jan', t('scheduled.states.settled')), findsOneWidget);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('fits a small phone with large text ($language)', (tester) async {
      final h = loan(language: language);
      part(h, 'rent-jan', 100000, 10000);
      await h.openItem(tester, 'rent', small: true);
      await scrollTo(tester, byKey('days-coming'));
      await tapKey(tester, 'item-settle');
      await scrollTo(tester, byKey('settle-save'));
      expect(tester.takeException(), isNull);
    });
  }
}
