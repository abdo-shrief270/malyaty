import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const _confirm = 'POST /scheduled-occurrences/rent-dec/confirm';

void main() {
  final sheet = byKey('answer-sheet');
  Finder heading(String title, {String kind = 'outflow'}) =>
      find.text(t('scheduled.confirm.$kind.title', params: {'title': '\u2068$title\u2069'}));

  testWidgets('what went as planned is recorded with one tap, and everything loads again', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    final before = {
      for (final route in ['GET /accounts', 'GET /dashboard', 'GET /scheduled-items']) route: h.api.sent(route).length,
    };
    await tapKey(tester, 'confirm-rent-dec');
    expect(heading('الإيجار'), findsOneWidget);
    expect(find.text(t('scheduled.confirm.text', params: {'date': '1 ديسمبر 2026'})), findsOneWidget);
    expect(inside('answer-account', 'حساب الراتب'), findsOneWidget);
    expect(inside('answer-day', '1 ديسمبر 2026'), findsOneWidget);
    await tapKey(tester, 'answer-save');
    expect(sheet, findsNothing);
    expect(h.api.lastBody(_confirm), {'occurred_on': '2026-12-01'});
    expect(h.api.sent(_confirm).single.headers['Idempotency-Key'], isNotEmpty);
    expect(find.text(t('scheduled.confirm.outflow.done')), findsOneWidget);
    expect(byKey('day-rent-dec'), findsNothing);
    expect(byKey('day-power-dec'), findsOneWidget);
    for (final MapEntry(key: route, value: times) in before.entries) {
      expect(h.api.sent(route).length, greaterThan(times), reason: route);
    }
  });

  testWidgets('what was different is sent: the amount, the day and the account', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-rent-dec');
    await fill(tester, 'answer-amount EGP', '٨٢٠٠');
    await tapKey(tester, 'answer-account');
    await tapText(tester, 'نقدية البيت');
    await tapKey(tester, 'answer-day');
    await tapText(tester, '3');
    await tapText(tester, 'حسنًا');
    await tapKey(tester, 'answer-save');
    expect(h.api.lastBody(_confirm), {'amount': money(820000), 'account_id': 'cash', 'occurred_on': '2026-12-03'});
  });

  testWidgets('a bill that changes asks for its amount', (tester) async {
    final h = ScheduledHarness()..hideBalances();
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-power-dec');
    expect(find.text(t('scheduled.confirm.estimate')), findsOneWidget);
    final field = find.descendant(of: byKey('answer-amount EGP'), matching: find.byType(EditableText));
    expect(tester.widget<EditableText>(field).focusNode.hasFocus, isTrue);
    await fill(tester, 'answer-amount EGP', '');
    await tapKey(tester, 'answer-save');
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'answer-amount EGP', '0');
    await tapKey(tester, 'answer-save');
    expect(find.text(t('transactions.error.amount')), findsOneWidget);
    await fill(tester, 'answer-amount EGP', '712.50');
    await tapKey(tester, 'answer-save');
    expect(h.api.lastBody('POST /scheduled-occurrences/power-dec/confirm'), {
      'amount': money(71250),
      'occurred_on': today,
    });
  });

  testWidgets('an account in another currency needs its amount', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-rent-dec');
    await tapKey(tester, 'answer-account');
    await tapText(tester, 'توفير بالدولار');
    await tapKey(tester, 'answer-save');
    expect(h.api.sent(_confirm), isEmpty);
    expect(find.text(t('validation.required')), findsOneWidget);
    await fill(tester, 'answer-amount USD', '160');
    await tapKey(tester, 'answer-save');
    expect(h.api.lastBody(_confirm), {
      'amount': money(16000, 'USD'),
      'account_id': 'dollars',
      'occurred_on': '2026-12-01',
    });
  });

  testWidgets('says so when something private goes into a shared account', (tester) async {
    final h = ScheduledHarness();
    h.changeItem('gym', {'status': 'active'});
    h.days = [dayJson('rent-dec', h.itemOf('gym'), '2026-12-01')];
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-rent-dec');
    expect(byKey('answer-shared'), findsNothing);
    await tapKey(tester, 'answer-account');
    await tapText(tester, 'نقدية البيت');
    expect(byKey('answer-shared'), findsOneWidget);
  });

  testWidgets('an account in the archive is not offered again', (tester) async {
    final h = ScheduledHarness();
    final old = itemJson('old', 'النت القديم', account: {'id': 'old', 'name': 'حساب قديم', 'type': 'bank'});
    h.days = [dayJson('rent-dec', old, '2026-12-01', problem: 'account_archived')];
    await h.openRepeating(tester);
    expect(find.text(t('scheduled.problems.account_archived')), findsOneWidget);
    await tapKey(tester, 'confirm-rent-dec');
    expect(inside('answer-account', t('transactions.pick_account')), findsWidgets);
    await tapKey(tester, 'answer-save');
    expect(h.api.sent(_confirm), isEmpty);
    await tapKey(tester, 'answer-account');
    await tapText(tester, 'نقدية البيت');
    await tapKey(tester, 'answer-save');
    expect(h.api.lastBody(_confirm), {'account_id': 'cash', 'occurred_on': '2026-12-01'});
  });

  testWidgets('a lost answer says so, and trying again records it once', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    h.api.on(_confirm, (request) {
      h.pay('rent-dec', const {});
      throw http.ClientException('lost');
    });
    await tapKey(tester, 'confirm-rent-dec');
    await tapKey(tester, 'answer-save');
    expect(byKey('answer-unsure'), findsOneWidget);
    // The list behind it was asked for again.
    expect(byKey('day-rent-dec'), findsNothing);
    h.api.on(_confirm, (_) => FakeApi.jsonResponse({'data': h.dayOf('rent-dec')}));
    await tapKey(tester, 'answer-save');
    expect(sheet, findsNothing);
    final keys = [for (final request in h.api.sent(_confirm)) request.headers['Idempotency-Key']];
    expect(keys, hasLength(2));
    expect(keys.toSet(), hasLength(1));
  });

  testWidgets('an error of the API says that it may be recorded, and gets a new key', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    h.api.fails(_confirm, 500, 'server_error');
    await tapKey(tester, 'confirm-rent-dec');
    await tapKey(tester, 'answer-save');
    expect(byKey('answer-unsure'), findsOneWidget);
    await tapKey(tester, 'answer-save');
    // The API would only give the same answer to the same key, and a day is never recorded twice.
    expect({for (final request in h.api.sent(_confirm)) request.headers['Idempotency-Key']}, hasLength(2));
  });

  testWidgets('somebody else was faster: the sheet closes and the list is right', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-rent-dec');
    h.pay('rent-dec', const {});
    h.api.fails(_confirm, 409, 'occurrence_not_open', message: 'سُجّل هذا اليوم من قبل.');
    await tapKey(tester, 'answer-save');
    expect(sheet, findsNothing);
    expect(find.text('سُجّل هذا اليوم من قبل.'), findsOneWidget);
    expect(byKey('day-rent-dec'), findsNothing);
  });

  testWidgets('what the API refuses stands at its field, or over the button', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester, small: true);
    await tapKey(tester, 'confirm-rent-dec');
    h.api.fails(
      _confirm,
      422,
      'validation_failed',
      details: {
        'fields': {
          'account_id': ['هذا الحساب في الأرشيف.'],
        },
      },
    );
    await tapKey(tester, 'answer-save');
    expect(inside('answer-account', 'هذا الحساب في الأرشيف.'), findsOneWidget);
    h.api.fails(_confirm, 422, 'exchange_rate_missing', message: 'لا يوجد سعر صرف.');
    await tapKey(tester, 'answer-save');
    expect(find.text('لا يوجد سعر صرف.'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('one that has to be approved stays open and says so', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    h.api.on(_confirm, (_) {
      h.changeDay('rent-dec', {'transaction': dayEntry('e1', status: 'pending')});
      return FakeApi.jsonResponse({'data': h.dayOf('rent-dec')});
    });
    await tapKey(tester, 'confirm-rent-dec');
    await tapKey(tester, 'answer-save');
    expect(find.text(t('transactions.needs_approval')), findsOneWidget);
    expect(byKey('day-rent-dec'), findsOneWidget);
  });

  testWidgets('what waits already is where the sheet starts', (tester) async {
    final h = ScheduledHarness();
    h.changeDay('rent-dec', {
      'transaction': {...dayEntry('e1', status: 'pending', day: '2026-12-02'), 'account_id': 'cash'},
    });
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-rent-dec');
    expect(inside('answer-account', 'نقدية البيت'), findsOneWidget);
    expect(inside('answer-day', '2 ديسمبر 2026'), findsOneWidget);
    await tapKey(tester, 'answer-save');
    expect(h.api.lastBody(_confirm), {'occurred_on': '2026-12-02'});
  });

  testWidgets('what was changed is not lost without a question', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-rent-dec');
    // Nothing was changed: no question.
    await tester.tapAt(const Offset(10, 60));
    await tester.pumpAndSettle();
    expect(sheet, findsNothing);
    await tapKey(tester, 'confirm-rent-dec');
    await fill(tester, 'answer-amount EGP', '1');
    // Pulling it down does nothing.
    await tester.drag(sheet, const Offset(0, 600));
    await tester.pumpAndSettle();
    expect(sheet, findsOneWidget);
    await tester.tapAt(const Offset(10, 60));
    await tester.pumpAndSettle();
    expect(find.text(t('leave.title')), findsOneWidget);
    await tapText(tester, t('leave.stay'));
    expect(sheet, findsOneWidget);
    await tapKey(tester, 'answer-cancel');
    await tapText(tester, t('leave.unsaved'));
    expect(sheet, findsNothing);
    expect(h.api.sent(_confirm), isEmpty);
  });

  testWidgets('hidden amounts stay hidden until somebody wants to change one', (tester) async {
    final h = ScheduledHarness()..hideBalances();
    await h.openRepeating(tester);
    await tapKey(tester, 'confirm-rent-dec');
    expect(byKey('answer-amount EGP'), findsNothing);
    await tapKey(tester, 'answer-amount-hidden');
    expect(byKey('answer-amount EGP'), findsOneWidget);
  });

  testWidgets('the sheet closes with the workspace, and a late answer says nothing there', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    final answer = Completer<http.Response>();
    h.api.on(_confirm, (_) => answer.future);
    await tapKey(tester, 'confirm-rent-dec');
    await tester.tap(byKey('answer-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(sheet, findsNothing);
    h.pay('rent-dec', const {});
    answer.complete(FakeApi.jsonResponse({'data': h.dayOf('rent-dec')}));
    await tester.pumpAndSettle();
    expect(find.text(t('scheduled.confirm.outflow.done')), findsNothing);
  });

  testWidgets('leaving while it is saved asks, and the result is told', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    final answer = Completer<http.Response>();
    h.api.on(_confirm, (_) => answer.future);
    await tapKey(tester, 'confirm-rent-dec');
    await tester.tap(byKey('answer-save'));
    await tester.pump();
    await tester.tap(byKey('answer-cancel'));
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.text(t('leave.saving')), findsOneWidget);
    await tester.tap(find.text(t('leave.go')));
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pump(const Duration(milliseconds: 400));
    answer.complete(FakeApi.error(422, 'balance_out_of_range', 'الرصيد أكبر من اللازم.'));
    await tester.pumpAndSettle();
    expect(find.text('الرصيد أكبر من اللازم.'), findsOneWidget);
  });

  testWidgets('a day is left out after a question', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester, small: true);
    await tapKey(tester, 'skip-rent-dec');
    expect(find.text(t('scheduled.skip.text')), findsOneWidget);
    await tapText(tester, t('common.cancel'));
    expect(h.api.sent('POST /scheduled-occurrences/rent-dec/skip'), isEmpty);
    await tapKey(tester, 'skip-rent-dec');
    await tapText(tester, t('scheduled.skip.action'));
    expect(find.text(t('scheduled.skip.done')), findsOneWidget);
    expect(byKey('day-rent-dec'), findsNothing);
  });

  testWidgets('a lost answer to leaving a day out says so, and the list is asked for again', (tester) async {
    final h = ScheduledHarness();
    await h.openRepeating(tester);
    h.api.on('POST /scheduled-occurrences/rent-dec/skip', (_) {
      h.changeDay('rent-dec', {'status': 'skipped'});
      throw http.ClientException('lost');
    });
    await tapKey(tester, 'skip-rent-dec');
    await tapText(tester, t('scheduled.skip.action'));
    expect(find.text(t('transactions.error.maybe_done')), findsOneWidget);
    expect(byKey('day-rent-dec'), findsNothing);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('the sheet fits a small phone with large text ($language)', (tester) async {
      final h = ScheduledHarness(language: language);
      await h.openRepeating(tester, small: true);
      for (final id in ['rent-dec', 'power-dec']) {
        await tapKey(tester, 'confirm-$id');
        await scrollTo(tester, byKey('answer-save'));
        expect(tester.takeException(), isNull);
        await tapKey(tester, 'answer-cancel');
      }
    });
  }
}
