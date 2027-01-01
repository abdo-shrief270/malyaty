import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/currency/currency_feature.dart' show rateChangesProvider;
import 'package:malyaty/features/forecast/forecast_feature.dart' show openAhead;
import 'package:malyaty/features/goals/goals_feature.dart' show goalChangesProvider;
import 'package:malyaty/features/scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import 'package:malyaty/features/transactions/transactions_feature.dart' show OfflineNotice, transactionChangesProvider;

import 'package:material_ui/material_ui.dart' show Size;

import '../accounts/support.dart' show accountsAnswer;
import 'support.dart';

const safeRoute = 'GET /safe-to-spend';

/// What the home page says about the money that is left.
void main() {
  Future<void> reload(WidgetTester tester) async {
    await tester.fling(byKey('safe-label'), const Offset(0, 400), 1500);
    await tester.pumpAndSettle();
  }

  for (final language in ['ar', 'en']) {
    testWidgets('the page opens with what can be spent and until when ($language)', (tester) async {
      final h = PlannedHarness(language: language);
      await h.pump(tester, small: true);
      expect(inside('safe-label', h.s('forecast.safe.title')), findsOneWidget);
      expect(inside('safe-amount', '27,000'), findsOneWidget);
      expect(find.text(h.s('forecast.until.payday', {'day': '5 ${h.s('month.1')}'})), findsOneWidget);
      // It stands above everything else that is arranged.
      await scrollTo(tester, byKey('to-pay'));
      expect(inside('to-pay', '19,250'), findsOneWidget);
      expect(inside('to-pay', h.s('forecast.to_pay.payday')), findsOneWidget);
      await scrollTo(tester, byKey('forecast-widget'));
      expect(inside('forecast-widget', h.s('forecast.widget.title')), findsOneWidget);
      // One question for all of them.
      expect(h.api.sent(safeRoute), hasLength(1));
      expect(h.api.sent('GET /forecast').single.url.queryParameters['months'], '1');
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('when it does not last, the words say so and no minus stands alone', (tester) async {
    final h = PlannedHarness()..inAccounts = 1000000;
    await h.pump(tester, small: true);
    expect(inside('safe-label', t('forecast.safe.short')), findsOneWidget);
    expect(inside('safe-amount', '9,250'), findsOneWidget);
    expect(inside('safe-amount', '-'), findsNothing);
  });

  testWidgets('without an income it is until the end of the month, and nothing ahead is no flat line', (tester) async {
    final h = PlannedHarness()..movements = [];
    await h.pump(tester, small: true);
    expect(find.text(t('forecast.until.month_end')), findsOneWidget);
    await scrollTo(tester, byKey('to-pay'));
    expect(inside('to-pay', t('forecast.to_pay.until', params: {'day': '31 ${t('date.month.12')}'})), findsOneWidget);
    await scrollTo(tester, byKey('forecast-widget'));
    expect(inside('forecast-widget', t('forecast.widget.empty')), findsOneWidget);
  });

  testWidgets('with no account there is no zero, but the way to add one', (tester) async {
    final h = PlannedHarness();
    h.api.on('GET /accounts', (request) => accountsAnswer(request, const []));
    await h.pump(tester, small: true);
    expect(byKey('safe-no-account'), findsOneWidget);
    expect(byKey('safe-amount'), findsNothing);
    expect(inside('safe-no-account', t('accounts.add')), findsOneWidget);
  });

  testWidgets('who cannot see the balances reads why, and nothing is asked', (tester) async {
    final h = PlannedHarness(permissions: [...aheadRights.where((right) => right != 'accounts.view')]);
    await h.pump(tester, small: true);
    expect(byKey('ahead-closed'), findsWidgets);
    expect(find.text(t('forecast.no_access')), findsWidgets);
    expect(h.api.sent(safeRoute), isEmpty);
    expect(h.api.sent('GET /forecast'), isEmpty);
  });

  testWidgets('currencies without a rate are named', (tester) async {
    final h = PlannedHarness()..missing = ['USD'];
    await h.pump(tester, small: true);
    expect(inside('safe-missing', h.strings.t('forecast.missing', {'currencies': ''}).substring(0, 4)), findsOneWidget);
  });

  group('income that is due and that nobody confirmed', () {
    Map<String, dynamic> pay(String planned) => {
      ...movementJson(
        today,
        2200000,
        group: 'income',
        kind: 'salary',
        title: 'الراتب',
        record: ('scheduled_occurrence', 'pay-now'),
        item: 'rent',
        plannedOn: planned,
        counts: false,
      ),
    };

    testWidgets('is said, today and when it is late, with the way to it', (tester) async {
      final h = PlannedHarness();
      h.movements = [pay(today), ...h.movements];
      await h.pump(tester, small: true);
      expect(inside('waiting-pay-now', 'اليوم'), findsOneWidget);
      expect(inside('waiting-pay-now', t('forecast.waiting.open')), findsOneWidget);

      h.movements = [pay('2026-12-20'), ...h.movements.skip(1)];
      await reload(tester);
      expect(inside('waiting-pay-now', '20 ديسمبر'), findsOneWidget);
      expect(inside('waiting-pay-now', 'اليوم'), findsNothing);
      await tapText(tester, t('forecast.waiting.open'));
      expect(h.api.sent('GET /scheduled-items/rent'), isNotEmpty);
    });

    testWidgets('leads nowhere for who cannot see what repeats', (tester) async {
      final h = PlannedHarness(permissions: [...aheadRights.where((right) => !right.startsWith('scheduled'))]);
      h.movements = [pay(today), ...h.movements];
      await h.pump(tester, small: true);
      expect(byKey('waiting-pay-now'), findsOneWidget);
      expect(inside('waiting-pay-now', t('forecast.waiting.open')), findsNothing);
    });
  });

  testWidgets('hidden balances hide every number here', (tester) async {
    final h = PlannedHarness()..hideBalances();
    await h.pump(tester, size: const Size(390, 2000));
    for (final amount in ['27,000', '19,250']) {
      expect(find.textContaining(amount, findRichText: true), findsNothing);
    }
    for (final tick in ['20', '40']) {
      expect(find.text(tick), findsNothing);
    }
    expect(byKey('safe-amount'), findsOneWidget);
  });

  testWidgets('an error offers to try again', (tester) async {
    final h = PlannedHarness();
    h.api.fails(safeRoute, 500, 'server_error');
    await h.pump(tester, size: const Size(390, 2000));
    expect(byKey('safe-amount'), findsNothing);
    expect(find.text(t('forecast.to_pay.unknown')), findsOneWidget);
    h.api.on(safeRoute, (request) => FakeApi.jsonResponse({'data': h.safe(h.isHome(request))}));
    await tapVisible(tester, find.text(t('common.try_again')).first);
    expect(inside('safe-amount', '27,000'), findsOneWidget);
  });

  testWidgets('an answer that is no answer is an error and no zero', (tester) async {
    final h = PlannedHarness();
    h.api.json(safeRoute, {'data': <String, Object>{}});
    await h.pump(tester, small: true);
    expect(byKey('safe-amount'), findsNothing);
    expect(find.text(t('common.try_again')), findsWidgets);
  });

  testWidgets('without a connection the last answer stands, marked, and calls no day today', (tester) async {
    final h = PlannedHarness();
    await h.pump(tester, size: const Size(390, 2000));
    h.api.offline = true;
    await reload(tester);
    expect(inside('safe-amount', '27,000'), findsOneWidget);
    expect(find.byType(OfflineNotice), findsWidgets);
    h.api.offline = false;
    h.inAccounts = 5000000;
    await tapVisible(
      tester,
      find.descendant(of: find.byType(OfflineNotice).first, matching: find.text(t('common.try_again'))),
    );
    expect(inside('safe-amount', '30,750'), findsOneWidget);
    expect(find.descendant(of: byKey('forecast-widget'), matching: find.byType(OfflineNotice)), findsNothing);
  });

  testWidgets('a refusal is not covered by what was kept', (tester) async {
    final h = PlannedHarness();
    await h.pump(tester, small: true);
    h.api.fails(safeRoute, 403, 'forbidden', message: 'لا يمكنك.');
    await reload(tester);
    expect(byKey('safe-amount'), findsNothing);
    expect(find.text('لا يمكنك.'), findsWidgets);
  });

  testWidgets('another workspace has its own number, and a late answer of the first says nothing', (tester) async {
    final h = PlannedHarness();
    final late = Completer<http.Response>();
    await h.pump(tester, small: true);
    final first = h.safe(true);
    h.api.on(safeRoute, (request) => h.isHome(request) ? late.future : FakeApi.jsonResponse({'data': h.safe(false)}));
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pump();
    late.complete(FakeApi.jsonResponse({'data': first}));
    await tester.pumpAndSettle();
    expect(inside('safe-amount', '27,000'), findsNothing);
    // Nothing is in this one.
    expect(byKey('safe-no-account'), findsOneWidget);
  });

  testWidgets('a write elsewhere asks again', (tester) async {
    final h = PlannedHarness();
    h.api.json('PUT /exchange-rates/override', {'data': null});
    await h.pump(tester, small: true);
    for (final write in [
      () => h.container.read(transactionChangesProvider.notifier).reload(),
      () => h.container.read(scheduledChangesProvider.notifier).reload(),
      () => h.container.read(goalChangesProvider.notifier).reload(),
      () => h.container
          .read(rateChangesProvider.notifier)
          .set(on: '2026-12-22', foreign: 'USD', base: 'USD', quote: 'EGP', rate: '50'),
    ]) {
      final asked = h.api.sent(safeRoute).length;
      h.inAccounts += 100000;
      write();
      await tester.pumpAndSettle();
      expect(h.api.sent(safeRoute).length, asked + 1);
    }
    expect(inside('safe-amount', '31,000'), findsOneWidget);
  });

  testWidgets('how it is worked out opens at that part', (tester) async {
    final h = PlannedHarness();
    await h.pump(tester, small: true);
    await tapKey(tester, 'safe-how');
    final top = tester.getTopLeft(byKey('worked-out')).dy;
    expect(top, inInclusiveRange(0, 320));
  });

  testWidgets('a viewer sees the numbers and may change nothing', (tester) async {
    final h = PlannedHarness(permissions: aheadViewerRights);
    await h.start(tester, openAhead);
    await scrollTo(tester, byKey('what-if'));
    expect(byKey('try-else'), findsNothing);
    expect(byKey('scenario-change-phone'), findsNothing);
    await scrollTo(tester, byKey('worked-out'));
    expect(byKey('change-settings'), findsNothing);
  });
}
