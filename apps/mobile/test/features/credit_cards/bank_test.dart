import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/credit_cards/credit_cards_feature.dart';

import 'support.dart';

const _record = 'POST /accounts/visa/card/suggestions';
const _add = 'POST /accounts/visa/rewards';

/// What the bank probably took, and what the card gave back.
void main() {
  Future<CardHarness> open(WidgetTester tester, {CardHarness? h, bool small = false}) async {
    final harness = h ?? CardHarness()
      ..suggestions = [suggestionJson('late_fee', 15000), suggestionJson('annual_fee', 60000)];
    await harness.start(tester, (context) => openCard(context, 'visa'), small: small);
    return harness;
  }

  group('a fee', () {
    testWidgets('is recorded as it was worked out, and the money follows', (tester) async {
      final h = await open(tester);
      expect(inside('suggestion-late_fee', '150'), findsOneWidget);
      final before = {
        for (final route in ['GET /cards', 'GET /accounts', 'GET /accounts/visa/statements'])
          route: h.api.sent(route).length,
      };
      await tapKey(tester, 'suggestion-record-late_fee');
      expect(find.text(t('cards.fee.title.late_fee')), findsOneWidget);
      await tapKey(tester, 'sheet-save');
      expect(h.api.lastBody(_record), {'kind': 'late_fee', 'statement_id': 'st-dec'});
      expect(h.api.sent(_record).single.headers['Idempotency-Key'], isNotEmpty);
      expect(byKey('fee-sheet'), findsNothing);
      expect(find.text(t('transactions.added')), findsOneWidget);
      expect(byKey('suggestion-late_fee'), findsNothing);
      expect(byKey('suggestion-annual_fee'), findsOneWidget);
      for (final MapEntry(key: route, value: times) in before.entries) {
        expect(h.api.sent(route).length, greaterThan(times), reason: route);
      }
    });

    testWidgets('of another amount and day is sent as it was', (tester) async {
      final h = await open(tester);
      await tapKey(tester, 'suggestion-record-annual_fee');
      await fill(tester, 'fee-amount', '0');
      await tapKey(tester, 'sheet-save');
      expect(inside('fee-sheet', t('transactions.error.amount')), findsOneWidget);
      await fill(tester, 'fee-amount', '٥٥٠');
      expect(inside('fee-sheet', t('transactions.error.amount')), findsNothing);
      await tapKey(tester, 'fee-day');
      await tapText(tester, '3');
      await tapText(tester, 'حسنًا');
      await tapKey(tester, 'sheet-save');
      expect(h.api.lastBody(_record), {
        'kind': 'annual_fee',
        'statement_id': null,
        'amount': money(55000),
        'occurred_on': '2026-12-03',
      });
    });

    testWidgets('that waits for approval says so', (tester) async {
      final h = await open(tester);
      h.api.json(_record, {
        'data': {'transaction_id': 'x', 'status': 'pending'},
      }, status: 201);
      await tapKey(tester, 'suggestion-record-late_fee');
      await tapKey(tester, 'sheet-save');
      expect(find.text(t('transactions.needs_approval')), findsOneWidget);
    });

    testWidgets('whose answer is lost is not recorded twice, and that is said until it is known', (tester) async {
      final h = await open(tester);
      h.api.on(_record, (request) {
        h.recordFee(request);
        throw http.ClientException('lost');
      });
      await tapKey(tester, 'suggestion-record-late_fee');
      await tapKey(tester, 'sheet-save');
      expect(byKey('fee-unsure'), findsOneWidget);
      h.api.fails(_record, 429, 'rate_limited');
      await tapKey(tester, 'sheet-save');
      expect(byKey('fee-unsure'), findsOneWidget);
      h.api.on(_record, h.recordFee);
      await tapKey(tester, 'sheet-save');
      expect(byKey('fee-sheet'), findsNothing);
      expect(h.addedOnce, 1);
    });

    testWidgets('that somebody else recorded is asked about no more', (tester) async {
      final h = await open(tester);
      h.api.fails(_record, 409, 'suggestion_gone', message: 'سُجّلت بالفعل.');
      await tapKey(tester, 'suggestion-record-late_fee');
      h.suggestions = [];
      await tapKey(tester, 'sheet-save');
      expect(byKey('fee-sheet'), findsNothing);
      expect(find.text('سُجّلت بالفعل.'), findsOneWidget);
      expect(byKey('card-suggestions'), findsNothing);
    });

    testWidgets('without a rate says which day has none', (tester) async {
      final h = await open(tester);
      h.api.fails(_record, 422, 'exchange_rate_missing', details: {'base': 'EGP', 'quote': 'USD', 'on': '2026-12-22'});
      await tapKey(tester, 'suggestion-record-late_fee');
      await tapKey(tester, 'sheet-save');
      expect(find.text(t('transactions.error.no_rate', params: {'date': '22 ديسمبر 2026'})), findsOneWidget);
    });

    testWidgets('a no is remembered on this phone, for this workspace', (tester) async {
      final h = await open(tester);
      await tapKey(tester, 'suggestion-no-late_fee');
      await tapKey(tester, 'suggestion-no-annual_fee');
      expect(byKey('card-suggestions'), findsNothing);
      expect(h.api.sent(_record), isEmpty);
      final key = h.prefs.values.keys.singleWhere((key) => key.startsWith('credit_cards.no.'));
      expect(key, contains('01WSHOME.visa'));
      expect(h.prefs.values[key], 'late_fee:st-dec annual_fee:2026');
      // The next statement asks anew.
      h.suggestions = [suggestionJson('late_fee', 15000, statement: 'st-jan'), suggestionJson('annual_fee', 60000)];
      h.container.read(cardChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(byKey('suggestion-late_fee'), findsOneWidget);
      expect(byKey('suggestion-annual_fee'), findsNothing);
    });

    testWidgets('whose answer comes late says nothing in another workspace', (tester) async {
      final h = await open(tester);
      final answer = Completer<http.Response>();
      h.api.on(_record, (_) => answer.future);
      await tapKey(tester, 'suggestion-record-late_fee');
      await tester.tap(byKey('sheet-save'));
      await tester.pump();
      h.switchWorkspace('01WSSHOP');
      answer.complete(
        FakeApi.jsonResponse({
          'data': {'transaction_id': 'x', 'status': 'posted'},
        }, 201),
      );
      await tester.pumpAndSettle();
      expect(find.text(t('transactions.added')), findsNothing);
    });
  });

  group('a reward', () {
    Future<void> add(WidgetTester tester) => tapText(tester, t('cards.rewards.add'));

    testWidgets('is written down with its note', (tester) async {
      final h = await open(tester);
      await scrollTo(tester, byKey('reward-r1'));
      await add(tester);
      await tapKey(tester, 'sheet-save');
      expect(inside('reward-value', t('validation.required')), findsOneWidget);
      await fill(tester, 'reward-value', '22.50');
      await fill(tester, 'reward-note', 'عن ديسمبر');
      await tapKey(tester, 'sheet-save');
      expect(h.api.lastBody(_add), {'kind': 'cashback', 'value': 2250, 'note': 'عن ديسمبر'});
      await scrollTo(tester, byKey('reward-new1'));
      expect(inside('reward-new1', '22.50'), findsOneWidget);
    });

    testWidgets('of points is a whole number', (tester) async {
      final h = CardHarness()
        ..cards = [cardJson('visa', 'بطاقة', settings: settingsJson(reward: 'points'), cashback: null)]
        ..rewards = [rewardJson('r1', 3, '2026-12-14', kind: 'points')];
      await open(tester, h: h);
      await scrollTo(tester, byKey('reward-r1'));
      expect(inside('reward-r1', '3 نقاط'), findsOneWidget);
      await add(tester);
      await fill(tester, 'reward-value', '0');
      await tapKey(tester, 'sheet-save');
      expect(inside('reward-value', t('cards.rewards.missing_points')), findsOneWidget);
      await fill(tester, 'reward-value', '١٢٠٠');
      await tapKey(tester, 'sheet-save');
      expect(h.api.lastBody(_add), {'kind': 'points', 'value': 1200});
      expect(find.text('1,200 نقطة'), findsOneWidget);
    });

    testWidgets('whose answer is lost is not added twice', (tester) async {
      final h = await open(tester);
      h.api.on(_add, (request) {
        h.addReward(request);
        throw http.ClientException('lost');
      });
      await scrollTo(tester, byKey('reward-r1'));
      await add(tester);
      await fill(tester, 'reward-value', '10');
      await tapKey(tester, 'sheet-save');
      expect(find.text(t('cards.rewards.unsure.lost')), findsOneWidget);
      h.api.fails(
        _add,
        422,
        'validation_failed',
        details: {
          'fields': {
            'note': ['الملاحظة طويلة.'],
          },
        },
      );
      await tapKey(tester, 'sheet-save');
      expect(find.text(t('cards.rewards.unsure.lost')), findsOneWidget);
      expect(find.text('الملاحظة طويلة.'), findsOneWidget);
      h.api.on(_add, h.addReward);
      await tapKey(tester, 'sheet-save');
      expect(h.addedOnce, 1);
      // A server that fails keeps its answer: only a new one helps then, and only when somebody asks for it.
      h.api.fails(_add, 500, 'server_error');
      await add(tester);
      await fill(tester, 'reward-value', '11');
      await tapKey(tester, 'sheet-save');
      expect(find.text(t('cards.rewards.unsure.stuck')), findsOneWidget);
      h.api.on(_add, h.addReward);
      await tapText(tester, t('cards.rewards.unsure.again'));
      expect(h.addedOnce, 2);
    });

    testWidgets('is removed after a question, also when it is gone already', (tester) async {
      final h = await open(tester);
      await tapKey(tester, 'remove-r1');
      expect(find.text(t('cards.rewards.remove_text')), findsOneWidget);
      h.rewards = [];
      await tester.tap(find.text(t('cards.rewards.remove')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('cards.rewards.removed')), findsOneWidget);
      expect(find.text(t('cards.rewards.empty')), findsOneWidget);
    });

    testWidgets('that could not be removed stays, with the reason', (tester) async {
      final h = await open(tester);
      h.api.fails('DELETE /accounts/visa/rewards/r1', 403, 'forbidden');
      await tapKey(tester, 'remove-r1');
      await tester.tap(find.text(t('cards.rewards.remove')).last);
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('reward-r1'));
      expect(byKey('form-error'), findsOneWidget);
    });
  });

  for (final language in ['ar', 'en']) {
    testWidgets('the sheets fit a small phone with large text ($language)', (tester) async {
      final h = CardHarness(language: language)..suggestions = [suggestionJson('interest', 123456789)];
      await h.start(tester, (context) => openCard(context, 'visa'));
      await tapKey(tester, 'suggestion-record-interest');
      await scrollTo(tester, byKey('sheet-save'));
      await tapKey(tester, 'sheet-cancel');
      await scrollTo(tester, byKey('reward-r1'));
      await tapText(tester, h.s('cards.rewards.add'));
      await tapKey(tester, 'sheet-save');
      expect(tester.takeException(), isNull);
    });
  }
}
