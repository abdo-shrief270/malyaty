import 'dart:async';

import 'package:flutter/semantics.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/scheduled/presentation/scheduled_providers.dart' show upcomingProvider;
import 'package:malyaty/features/scheduled/presentation/scheduled_screen.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

void main() {
  testWidgets('shows what waits first, then money out and money in', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    double top(Finder finder) => tester.getTopLeft(finder).dy;
    expect(find.text(t('scheduled.waiting.title')), findsOneWidget);
    expect(inside('day-rent-dec', '1 ديسمبر 2026'), findsOneWidget);
    expect(inside('day-rent-dec', t('scheduled.states.overdue')), findsOneWidget);
    expect(inside('day-power-dec', t('scheduled.states.due')), findsOneWidget);
    expect(inside('day-power-dec', t('scheduled.about')), findsOneWidget);
    // Nothing that has not come yet.
    expect(byKey('day-pay-dec'), findsNothing);
    expect(top(byKey('day-rent-dec')), lessThan(top(byKey('day-power-dec'))));
    final asked = h.api.sent('GET /scheduled-occurrences').last.url.queryParameters;
    expect(asked['filter[status]'], 'open');
    // The workspace can be a day ahead of the phone.
    expect(asked['filter[due_on][to]'], '2026-12-23');

    await scrollTo(tester, byKey('item-internet'));
    expect(inside('item-internet', 'كل 30 يومًا · القادم 5 يناير 2027'), findsOneWidget);
    await scrollTo(tester, byKey('item-gym'));
    expect(inside('item-gym', t('scheduled.statuses.paused')), findsOneWidget);
    expect(inside('item-gym', t('accounts.private')), findsOneWidget);
    // One that is paused has no next day.
    expect(inside('item-gym', 'القادم'), findsNothing);
    await scrollTo(tester, byKey('item-pay'));
    expect(inside('item-pay', '+25,000'), findsOneWidget);
    expect(
      top(find.text(t('scheduled.directions.outflow'))),
      lessThan(top(find.text(t('scheduled.directions.inflow')))),
    );
  });

  for (final language in ['ar', 'en']) {
    testWidgets('fits a small phone with large text ($language)', (tester) async {
      final h = ScheduledHarness(language: language);
      h.changeDay('rent-dec', {'problem': 'account_archived'});
      await h.openRepeating(tester, small: true);
      expect(find.text(t('scheduled.waiting.title', language: language)), findsOneWidget);
      expect(inside('day-rent-dec', t('scheduled.problems.account_archived', language: language)), findsOneWidget);
      for (final id in ['rent', 'power', 'internet', 'gym', 'pay']) {
        await scrollTo(tester, byKey('item-$id'));
      }
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('an empty list leads to the first one', (tester) async {
    final h = ScheduledHarness()
      ..items = []
      ..days = [];
    await h.openRepeating(tester, small: true);
    expect(find.text(t('scheduled.empty')), findsOneWidget);
    expect(find.text(t('scheduled.waiting.title')), findsNothing);
    await tapText(tester, t('scheduled.add'));
    expect(find.text(t('scheduled.form.add_title')), findsOneWidget);
  });

  testWidgets('a viewer sees it all and can change nothing', (tester) async {
    final h = ScheduledHarness(permissions: [...viewerRights, 'scheduled.view']);
    await h.openRepeating(tester);
    expect(byKey('day-rent-dec'), findsOneWidget);
    expect(find.byType(AppButton), findsNothing);
    h.items = [];
    h.days = [];
    await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 500), 2000);
    await tester.pumpAndSettle();
    expect(find.text(t('scheduled.empty_viewer')), findsOneWidget);
    expect(find.byType(AppButton), findsNothing);
  });

  testWidgets('adding needs the right to add transactions too', (tester) async {
    final h = ScheduledHarness(permissions: [...everyRight]..remove('transactions.create'));
    await h.openRepeating(tester);
    expect(byKey('scheduled-add'), findsNothing);
  });

  testWidgets('loading and a failure, with another try', (tester) async {
    final h = ScheduledHarness();
    final answer = Completer<http.Response>();
    h.api.on('GET /scheduled-items', (_) => answer.future);
    await h.pump(tester);
    await tester.tap(byKey('nav-scheduled'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.bySemanticsLabel(t('common.loading')), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    expect(find.text(t('error.generic')), findsOneWidget);
    h.api.on(
      'GET /scheduled-items',
      (_) => FakeApi.jsonResponse({
        'data': [h.itemOf('rent')],
        'meta': {'next_cursor': null},
      }),
    );
    await tapText(tester, t('common.try_again'));
    expect(byKey('item-rent'), findsOneWidget);
  });

  testWidgets('without what waits the rest is still there', (tester) async {
    final h = ScheduledHarness();
    h.api.fails('GET /scheduled-occurrences', 500, 'server_error', message: '');
    await h.openRepeating(tester);
    expect(find.text(t('error.generic')), findsOneWidget);
    expect(byKey('item-rent'), findsOneWidget);
  });

  testWidgets('a refusal takes everything off the screen and the phone, also when the next try gets no answer', (
    tester,
  ) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    expect(h.kept, contains('الإيجار'));
    for (final route in ['GET /scheduled-items', 'GET /scheduled-occurrences', 'GET /dashboard']) {
      h.api.fails(route, 403, 'forbidden', message: 'لا يمكنك.');
    }
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('item-rent'), findsNothing);
    expect(find.text('لا يمكنك.'), findsOneWidget);
    expect(h.kept, isNot(contains('الإيجار')));
    h.api.offline = true;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('item-rent'), findsNothing);
    expect(byKey('day-rent-dec'), findsNothing);
  });

  testWidgets('an older answer that comes after a refusal is not kept on the phone', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    const meta = {'next_cursor': null};
    final answers = {
      'GET /scheduled-items': {'data': h.items, 'meta': meta},
      'GET /scheduled-occurrences': {'data': h.days, 'meta': meta},
      'GET /dashboard': {
        'widgets': [
          {
            'key': 'upcoming',
            'data': {'occurrences': h.days, 'count': h.days.length},
          },
        ],
      },
    };
    final late = Completer<void>();
    for (final MapEntry(key: route, value: answer) in answers.entries) {
      h.api.on(route, (_) => late.future.then((_) => FakeApi.jsonResponse(answer)));
    }
    // The home page is behind this one, and asks only while somebody looks at it.
    h.container.listen(upcomingProvider, (_, _) {});
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pump();
    for (final route in answers.keys) {
      h.api.fails(route, 403, 'forbidden', message: 'لا يمكنك.');
    }
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(h.kept, isNot(contains('الإيجار')));
    late.complete();
    await tester.pumpAndSettle();
    expect(h.kept, isNot(contains('الإيجار')));
    expect(find.text('لا يمكنك.'), findsOneWidget);
  });

  testWidgets('without a connection the last list stays, says so, and answers nothing', (tester) async {
    final h = ScheduledHarness();
    // Who it is paid to is not kept.
    h.changeItem('rent', {
      'contact': {'id': 'mona', 'name': 'منى السيد'},
    });
    await h.start(tester, openScheduled, small: false);
    await goBack(tester);
    expect(h.kept, contains('الكهرباء'));
    expect(h.kept, isNot(contains('منى السيد')));

    h.api.offline = true;
    unawaited(openScheduled(tester.element(find.byType(Scaffold).first)));
    await tester.pumpAndSettle();
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(byKey('day-rent-dec'), findsOneWidget);
    expect(byKey('confirm-rent-dec'), findsNothing);
    h.api.offline = false;
    await tapText(tester, t('common.try_again'));
    expect(find.text(t('home.offline')), findsNothing);
    expect(byKey('confirm-rent-dec'), findsOneWidget);
  });

  testWidgets('another workspace never shows the last one’s, also when its answer comes late', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    final late = Completer<http.Response>();
    final before = h.items;
    h.api.on('GET /scheduled-items', (request) {
      final isHome = request.headers['X-Workspace-Id'] == '01WSHOME';
      return isHome
          ? late.future
          : FakeApi.jsonResponse({
              'data': <Object>[],
              'meta': {'next_cursor': null},
            });
    });
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pump();
    expect(byKey('item-rent'), findsNothing);
    await tester.pumpAndSettle();
    late.complete(
      FakeApi.jsonResponse({
        'data': before,
        'meta': {'next_cursor': null},
      }),
    );
    await tester.pumpAndSettle();
    expect(find.text('الإيجار'), findsNothing);
    await tester.tap(byKey('nav-scheduled'));
    await tester.pumpAndSettle();
    expect(find.text('الإيجار'), findsNothing);
    expect(find.text(t('scheduled.empty')), findsOneWidget);
  });

  testWidgets('a long list comes in parts, and the parts stay after a change elsewhere', (tester) async {
    final h = ScheduledHarness();
    h
      ..days = []
      ..items = [for (var i = 0; i < 35; i++) itemJson('i$i', 'شيء $i')];
    await h.openRepeating(tester);
    await scrollTo(tester, byKey('more-outflow'));
    expect(byKey('item-i30'), findsNothing);
    await tapText(tester, t('common.show_more'));
    await scrollTo(tester, byKey('item-i34'));
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await scrollTo(tester, byKey('item-i34'));
  });

  testWidgets('a pushed list closes with the workspace', (tester) async {
    final h = ScheduledHarness();
    await h.start(tester, openScheduled, small: false);
    expect(find.byType(ScheduledScreen), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(find.byType(ScheduledScreen), findsNothing);
  });

  testWidgets('hidden amounts are hidden, and the buttons say what they are about', (tester) async {
    final semantics = tester.ensureSemantics();
    final h = ScheduledHarness()..hideBalances();
    await h.openRepeating(tester);
    expect(find.textContaining('8,000', findRichText: true), findsNothing);
    final button = tester.getSemantics(byKey('confirm-rent-dec'));
    expect(button.label, contains('الإيجار'));
    expect(button.label, contains('1 ديسمبر 2026'));
    expect(button.getSemanticsData().hasAction(SemanticsAction.tap), isTrue);
    await expectLater(tester, meetsGuideline(androidTapTargetGuideline));
    await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
    semantics.dispose();
  });
}
