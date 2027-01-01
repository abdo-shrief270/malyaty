import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_item_screen.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_screen.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;

import 'support.dart';

void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('what is late, due and coming, answered right there ($language)', (tester) async {
      final h = ScheduledHarness(language: language);
      String say(String key) => t(key, language: language);
      await h.pump(tester, small: true);
      expect(find.text(say('home.widget.upcoming')), findsOneWidget);
      await scrollTo(tester, byKey('upcoming-pay-dec'));
      // What has not come yet is answered on its own screen.
      expect(byKey('confirm-pay-dec'), findsNothing);
      expect(tester.takeException(), isNull);
      await tapKey(tester, 'confirm-rent-dec');
      await tapKey(tester, 'answer-save');
      expect(find.text(say('scheduled.confirm.outflow.done')), findsOneWidget);
      expect(byKey('upcoming-rent-dec'), findsNothing);
      await waitForMessage(tester);
      await tapKey(tester, 'skip-power-dec');
      await tapText(tester, say('scheduled.skip.action'));
      expect(byKey('upcoming-power-dec'), findsNothing);
    });
  }

  testWidgets('says how many more there are, and leads to the list and to each item', (tester) async {
    final h = ScheduledHarness();
    h.days = [for (var i = 1; i <= 7; i++) dayJson('d$i', h.itemOf('rent'), '2027-01-0$i')];
    await h.pump(tester);
    expect(find.text(t('scheduled.widget.more', params: {'count': 2})), findsOneWidget);
    await tapVisible(tester, find.text('الإيجار').first);
    expect(find.byType(ScheduledItemScreen), findsOneWidget);
    await goBack(tester);
    await tapText(tester, t('scheduled.widget.all'));
    expect(find.byType(ScheduledScreen), findsOneWidget);
  });

  testWidgets('nothing is coming: the way to the first one, for who may add it', (tester) async {
    final h = ScheduledHarness()..days = [];
    await h.pump(tester);
    expect(find.text(t('scheduled.widget.empty')), findsOneWidget);
    await tapText(tester, t('scheduled.add'));
    expect(find.text(t('scheduled.form.add_title')), findsOneWidget);
  });

  testWidgets('a viewer sees it without buttons', (tester) async {
    final h = ScheduledHarness(permissions: [...viewerRights, 'scheduled.view']);
    await h.pump(tester);
    expect(byKey('upcoming-rent-dec'), findsOneWidget);
    expect(find.descendant(of: byKey('upcoming'), matching: find.byType(AppButton)), findsNothing);
    h.days = [];
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('scheduled.widget.empty')), findsOneWidget);
    expect(find.descendant(of: byKey('upcoming'), matching: find.byType(AppButton)), findsNothing);
  });

  testWidgets('loading, a failure and another try, and the last answer without a connection', (tester) async {
    final h = ScheduledHarness();
    final answer = Completer<http.Response>();
    h.api.on('GET /dashboard', (_) => answer.future);
    await h.pump(tester);
    expect(find.descendant(of: byKey('upcoming'), matching: find.byType(LoadingBlocks)), findsOneWidget);
    // No data for the widget is no empty month.
    answer.complete(
      FakeApi.jsonResponse({
        'widgets': [
          {'key': 'upcoming', 'data': null},
        ],
      }),
    );
    await tester.pumpAndSettle();
    expect(find.text(t('scheduled.widget.empty')), findsNothing);
    h.api.on(
      'GET /dashboard',
      (_) => FakeApi.jsonResponse({
        'widgets': [
          {
            'key': 'upcoming',
            'data': {
              'occurrences': [h.dayOf('rent-dec')],
              'count': 1,
            },
          },
        ],
      }),
    );
    await tapText(tester, t('common.try_again'));
    expect(byKey('upcoming-rent-dec'), findsOneWidget);
    h.api.offline = true;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('upcoming-rent-dec'), findsOneWidget);
    expect(find.text(t('home.offline')), findsWidgets);
  });

  testWidgets('follows a transaction elsewhere, and somebody who pulls the page down', (tester) async {
    final h = ScheduledHarness();
    await h.pump(tester);
    h.pay('rent-dec', const {});
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('upcoming-rent-dec'), findsNothing);
    h.pay('power-dec', const {});
    h.container.invalidate(capabilitiesLoaderProvider);
    await tester.pumpAndSettle();
    expect(byKey('upcoming-power-dec'), findsNothing);
  });

  testWidgets('another workspace never shows the last one’s', (tester) async {
    final h = ScheduledHarness();
    await h.pump(tester);
    expect(byKey('upcoming-rent-dec'), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pump();
    expect(byKey('upcoming-rent-dec'), findsNothing);
    await tester.pumpAndSettle();
    expect(find.text(t('scheduled.widget.empty')), findsOneWidget);
  });
}
