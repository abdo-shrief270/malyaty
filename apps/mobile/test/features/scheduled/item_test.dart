import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart' show contactsChangesProvider;
import 'package:malyaty/features/scheduled/presentation/scheduled_item_screen.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show transactionChangesProvider;

import 'support.dart';

void main() {
  final screen = find.byType(ScheduledItemScreen);

  testWidgets('says the plan in words, the days that come and what was recorded', (tester) async {
    final h = ScheduledHarness();
    h.changeItem('rent', {
      'contact': {'id': 'mona', 'name': 'منى السيد'},
    });
    await h.openItem(tester, 'rent');
    expect(find.text(t('scheduled.each_time.outflow')), findsOneWidget);
    expect(inside('item-plan', 'كل شهر · القادم 1 يناير 2027'), findsOneWidget);
    expect(inside('day-rent-dec', '1 ديسمبر 2026'), findsOneWidget);
    // Behind one that is late the next can be paid ahead. The rest can only be left out.
    expect(byKey('confirm-rent-dec'), findsOneWidget);
    expect(byKey('confirm-rent-jan'), findsOneWidget);
    expect(byKey('skip-rent-feb'), findsOneWidget);
    expect(byKey('confirm-rent-feb'), findsNothing);
    await scrollTo(tester, byKey('item-contact'));
    expect(inside('item-facts', t('scheduled.modes.confirm.title')), findsOneWidget);
    expect(inside('item-facts', 'البيت'), findsOneWidget);
    await scrollTo(tester, byKey('days-past'));
    expect(inside('day-rent-nov', '8,100'), findsOneWidget);
    expect(inside('day-rent-nov', t('scheduled.states.posted.outflow')), findsOneWidget);
  });

  testWidgets('the days that were recorded lead to their transaction', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'see-rent-nov');
    expect(find.text(t('transactions.one')), findsOneWidget);
  });

  testWidgets('without the right to see transactions there is no way to them', (tester) async {
    final h = ScheduledHarness(permissions: [...everyRight]..remove('transactions.view'));
    await h.openItem(tester, 'rent');
    await scrollTo(tester, byKey('day-rent-nov'));
    expect(byKey('see-rent-nov'), findsNothing);
  });

  testWidgets('a day ahead is paid with today, which the API knows best', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'confirm-rent-jan');
    expect(inside('answer-day', t('transactions.today')), findsOneWidget);
    await tapKey(tester, 'answer-save');
    expect(h.api.lastBody('POST /scheduled-occurrences/rent-jan/confirm'), isEmpty);
    await waitForMessage(tester);
    await scrollTo(tester, byKey('days-past'));
    expect(byKey('see-rent-jan'), findsOneWidget);
  });

  testWidgets('a day that was left out is brought back', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'reopen-rent-oct');
    expect(find.text(t('scheduled.reopen.done')), findsOneWidget);
    await scrollTo(tester, byKey('days-coming'));
    expect(byKey('skip-rent-oct'), findsOneWidget);
    expect(byKey('reopen-rent-oct'), findsNothing);
  });

  testWidgets('pausing and starting again', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    await tapKey(tester, 'item-pause');
    expect(find.text(t('scheduled.pause.done')), findsOneWidget);
    await scrollTo(tester, byKey('item-status'));
    // Nothing is recorded while it is paused.
    expect(byKey('confirm-rent-dec'), findsNothing);
    await waitForMessage(tester);
    await tapKey(tester, 'item-resume');
    expect(find.text(t('scheduled.resume.done')), findsOneWidget);
    expect(byKey('item-status'), findsNothing);
  });

  testWidgets('a pause that was done all the same counts, and one that was not says so', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    h.api.on('POST /scheduled-items/rent/pause', (_) {
      h.changeItem('rent', {'status': 'paused'});
      throw http.ClientException('lost');
    });
    await tapKey(tester, 'item-pause');
    expect(find.text(t('scheduled.pause.done')), findsOneWidget);

    h.changeItem('rent', {'status': 'active', 'can': itemJson('x', '')['can']});
    h.container.read(transactionChangesProvider.notifier).reload();
    await waitForMessage(tester);
    h.api.fails('POST /scheduled-items/rent/pause', 500, 'server_error');
    await tapKey(tester, 'item-pause');
    expect(find.text(t('transactions.error.maybe_done')), findsOneWidget);
  });

  testWidgets('deleting says what stays, and closes the screen', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    await tapKey(tester, 'item-rent');
    await tapKey(tester, 'item-remove');
    expect(find.text(t('scheduled.remove.text')), findsOneWidget);
    await tapText(tester, t('common.cancel'));
    expect(h.api.sent('DELETE /scheduled-items/rent'), isEmpty);
    await tapKey(tester, 'item-remove');
    await tapText(tester, t('scheduled.delete'));
    expect(screen, findsNothing);
    expect(find.text(t('scheduled.remove.done')), findsOneWidget);
    expect(byKey('item-rent'), findsNothing);
    expect(byKey('day-rent-dec'), findsNothing);
  });

  testWidgets('a lost answer to deleting is found out, and a refusal is said', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    h.api.fails('DELETE /scheduled-items/rent', 409, 'transaction_in_use', message: 'معاملة مطلوبة كما هي.');
    await tapKey(tester, 'item-remove');
    await tapText(tester, t('scheduled.delete'));
    expect(find.text('معاملة مطلوبة كما هي.'), findsOneWidget);
    h.api.on('DELETE /scheduled-items/rent', (_) {
      h.remove('rent');
      throw http.ClientException('lost');
    });
    await tapKey(tester, 'item-remove');
    await tapText(tester, t('scheduled.delete'));
    expect(screen, findsNothing);
    expect(find.text(t('scheduled.remove.done')), findsOneWidget);
  });

  testWidgets('one that somebody else deleted says so, and leaves the list too', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    h.remove('rent');
    await tapKey(tester, 'item-rent');
    expect(find.text(t('scheduled.gone')), findsOneWidget);
    expect(find.text(t('common.try_again')), findsNothing);
    await goBack(tester);
    expect(byKey('item-rent'), findsNothing);
  });

  testWidgets('follows a transaction that is cancelled elsewhere, and the name of its contact', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    await scrollTo(tester, byKey('see-rent-nov'));
    // Cancelling the transaction opens its day again.
    h.days = [
      for (final day in h.days) day['id'] == 'rent-nov' ? dayJson('rent-nov', h.itemOf('rent'), '2026-11-01') : day,
    ];
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('see-rent-nov'), findsNothing);
    await scrollTo(tester, byKey('confirm-rent-nov'));

    h.changeItem('rent', {
      'contact': {'id': 'mona', 'name': 'منى الجديدة'},
    });
    h.container.read(contactsChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await scrollTo(tester, byKey('item-contact'));
    expect(inside('item-contact', 'منى الجديدة'), findsOneWidget);
  });

  testWidgets('one that has ended has no days to come', (tester) async {
    final h = ScheduledHarness();
    h
      ..changeItem('rent', {
        'status': 'completed',
        'next_on': null,
        'can': {'update': true, 'pause': false, 'resume': false, 'delete': true},
      })
      ..days = [h.dayOf('rent-nov')];
    await h.openItem(tester, 'rent');
    expect(find.text(t('scheduled.status_text.completed')), findsOneWidget);
    expect(find.text(t('scheduled.coming')), findsNothing);
    expect(byKey('item-pause'), findsNothing);
  });

  testWidgets('what is paid in parts has its own name, and is not changed here', (tester) async {
    final h = ScheduledHarness();
    h.changeItem('rent', {'kind': 'loan'});
    await h.openItem(tester, 'rent');
    expect(find.text(t('scheduled.kinds.loan')), findsOneWidget);
    expect(byKey('item-edit'), findsNothing);
    expect(byKey('item-pause'), findsOneWidget);
  });

  testWidgets('a viewer reads it and changes nothing', (tester) async {
    final h = ScheduledHarness(permissions: [...viewerRights, 'scheduled.view']);
    await h.openItem(tester, 'rent');
    expect(byKey('day-rent-dec'), findsOneWidget);
    for (final key in ['confirm-rent-dec', 'skip-rent-dec', 'item-edit', 'item-pause', 'item-remove']) {
      expect(byKey(key), findsNothing);
    }
  });

  testWidgets('what was recorded where the user cannot see says only that', (tester) async {
    final h = ScheduledHarness();
    h.days = [dayJson('rent-nov', h.itemOf('rent'), '2026-11-01', status: 'posted', hidden: true)];
    await h.openItem(tester, 'rent');
    await scrollTo(tester, byKey('day-rent-nov'));
    expect(inside('day-rent-nov', t('scheduled.hidden')), findsOneWidget);
    expect(byKey('see-rent-nov'), findsNothing);
    expect(find.text(t('scheduled.coming_empty')), findsOneWidget);
  });

  testWidgets('loading, a failure with another try, and the last answer without a connection', (tester) async {
    final h = ScheduledHarness();
    final answer = Completer<http.Response>();
    h.api.on('GET /scheduled-items/rent', (_) => answer.future);
    await h.pump(tester);
    unawaited(openScheduledItem(tester.element(byKey('upcoming')), 'rent'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.byType(LoadingBlocks), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    expect(find.text(t('error.generic')), findsWidgets);
    h.knowsItem('rent');
    await tapVisible(tester, find.text(t('common.try_again')).hitTestable().first);
    expect(byKey('item-plan'), findsOneWidget);
    h.api.offline = true;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(byKey('item-plan'), findsOneWidget);
    // The API's last word stays, also when the next try gets no answer.
    h.api
      ..offline = false
      ..fails('GET /scheduled-items/rent', 403, 'forbidden', message: 'لا يمكنك.');
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.text('لا يمكنك.'), findsOneWidget);
    h.api.offline = true;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('item-plan'), findsNothing);
  });

  testWidgets('closes with the workspace', (tester) async {
    final h = ScheduledHarness();
    await h.openItem(tester, 'rent');
    final asked = h.api.sent('GET /scheduled-items/rent').length;
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(screen, findsNothing);
    expect(h.api.sent('GET /scheduled-items/rent'), hasLength(asked));
  });

  testWidgets('the days come in parts', (tester) async {
    final h = ScheduledHarness();
    final rent = h.itemOf('rent');
    h.days = [
      for (var i = 1; i <= 9; i++) dayJson('d$i', rent, '2027-0$i-01'),
      for (var i = 1; i <= 9; i++) dayJson('p$i', rent, '2025-0$i-01', status: 'posted', transaction: dayEntry('e1')),
      for (var i = 1; i <= 9; i++) dayJson('q$i', rent, '2024-0$i-01', status: 'skipped'),
    ];
    await h.openItem(tester, 'rent');
    expect(byKey('day-d3'), findsOneWidget);
    expect(byKey('day-d4'), findsNothing);
    await tapVisible(tester, find.descendant(of: byKey('more-coming'), matching: find.byType(AppButton)));
    expect(byKey('day-d9'), findsOneWidget);
    expect(byKey('more-coming'), findsOneWidget);
    expect(find.descendant(of: byKey('more-coming'), matching: find.byType(AppButton)), findsNothing);
    expect(byKey('day-q1'), findsNothing);
    await tapVisible(tester, find.descendant(of: byKey('more-past'), matching: find.byType(AppButton)));
    expect(byKey('day-q1'), findsOneWidget);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('fits a small phone with large text ($language)', (tester) async {
      final h = ScheduledHarness(language: language);
      for (final id in ['rent', 'internet', 'gym', 'pay', 'power']) {
        if (id == 'rent') {
          await h.openItem(tester, id, small: true);
        } else {
          unawaited(openScheduledItem(tester.element(screen.last), id));
          await tester.pumpAndSettle();
        }
        await scrollTo(tester, byKey('item-remove').last);
        expect(tester.takeException(), isNull);
      }
    });
  }
}
