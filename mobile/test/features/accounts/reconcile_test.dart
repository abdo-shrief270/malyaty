import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/privacy/balance_visibility.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import '../transactions/support.dart';

const check = 'POST /accounts/cash/reconcile';
const history = 'GET /accounts/cash/reconciliations';
const onDay = 'GET /accounts/cash/balance';

Map<String, dynamic> checkJson(
  String id, {
  String on = today,
  int real = 157000,
  int app = 145000,
  String currency = 'EGP',
  String? note,
  String? correction,
  String status = 'posted',
}) => {
  'id': id,
  'statement_on': on,
  'statement_balance': money(real, currency),
  'app_balance': money(app, currency),
  'difference': money(real - app, currency),
  'note': note,
  'adjustment': correction == null ? null : {'transaction_id': correction, 'status': status},
  'created_by': {'id': '01USER', 'name': 'Sara Adel'},
  'created_at': '2026-12-22T10:00:00Z',
};

Map<String, dynamic> dayJson(
  int amount, {
  String on = today,
  String currency = 'EGP',
  String? waiting,
  String waitingDay = today,
  int waitingAmount = 100,
}) => {
  'data': {
    'on': on,
    'balance': money(amount, currency),
    'waiting_adjustment': waiting == null
        ? null
        : {
            'transaction_id': waiting,
            'status': 'pending',
            'statement_on': waitingDay,
            'difference': money(waitingAmount, currency),
          },
  },
};

Map<String, dynamic> checksJson(List<Map<String, dynamic>> checks, {String? next}) => {
  'data': checks,
  'meta': {'next_cursor': next},
};

void main() {
  /// Starts the app on the page of the account `cash`, where the app has 1,450.00.
  Future<EntriesHarness> openPage(
    WidgetTester tester, {
    String language = 'ar',
    List<String> permissions = allRights,
    String type = 'cash',
    int balance = 145000,
    String currency = 'EGP',
    bool can = true,
    bool archived = false,
    List<Map<String, dynamic>> checks = const [],
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = EntriesHarness(language: language, permissions: permissions);
    h.places = [
      accountJson(
        'cash',
        'نقدية البيت',
        type: type,
        balance: balance,
        currency: currency,
        check: can,
        archived: archived,
      ),
      accountJson('salary', 'حساب الراتب'),
    ];
    h.api
      ..on(
        onDay,
        (r) => FakeApi.jsonResponse(dayJson(balance, on: r.url.queryParameters['on'] ?? today, currency: currency)),
      )
      ..json(history, checksJson(checks))
      ..json(check, {'data': checkJson('c1', correction: 'e1')}, status: 201);
    prepare?.call(h);
    await h.start(
      tester,
      (context) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const AccountScreen(id: 'cash'))),
    );
    return h;
  }

  Future<EntriesHarness> openForm(
    WidgetTester tester, {
    String language = 'ar',
    String type = 'cash',
    int balance = 145000,
    String currency = 'EGP',
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = await openPage(
      tester,
      language: language,
      type: type,
      balance: balance,
      currency: currency,
      prepare: prepare,
    );
    await tapKey(tester, 'account-check');
    return h;
  }

  Future<void> save(WidgetTester tester) => tapKey(tester, 'check-save');

  group('on the page', () {
    testWidgets('the check is offered only when it can be done', (tester) async {
      for (final can in [true, false]) {
        await openPage(tester, can: can);
        expect(byKey('account-check'), can ? findsOneWidget : findsNothing);
        await tester.pumpWidget(const SizedBox());
      }
    });

    for (final language in ['ar', 'en']) {
      testWidgets('the earlier checks say what came of them ($language)', (tester) async {
        await openPage(
          tester,
          language: language,
          checks: [
            checkJson('c1', correction: 'e1', note: 'بعد العد'),
            checkJson('c2', real: 140000, correction: 'e2', status: 'void', on: '2026-12-20'),
            checkJson('c3', real: 145000, on: '2026-12-10'),
            checkJson('c4', correction: 'e3', status: 'pending', on: '2026-12-05'),
          ],
        );
        String s(String key) => t(key, language: language);
        await scrollTo(tester, byKey('check-c4'));
        expect(inside('check-c1', '120'), findsOneWidget);
        expect(inside('check-c1', '1,570'), findsOneWidget);
        expect(inside('check-c1', 'بعد العد'), findsOneWidget);
        expect(inside('check-c1', s('accounts.checks.correction')), findsOneWidget);
        expect(inside('check-c2', s('accounts.checks.correction_cancelled')), findsOneWidget);
        expect(inside('check-c2', '50'), findsOneWidget);
        expect(inside('check-c3', s('accounts.checks.match')), findsOneWidget);
        expect(inside('check-c4', s('accounts.checks.correction_waiting')), findsOneWidget);
        expect(tester.takeException(), isNull);
      });
    }

    testWidgets('the earlier checks of a card say what was owed, and what the bank owed', (tester) async {
      await openPage(
        tester,
        type: 'credit_card',
        balance: 50000,
        checks: [
          checkJson('c1', real: 50000, app: 20000),
          checkJson('c2', real: 20000, app: 50000, on: '2026-12-20'),
          checkJson('c3', real: -30000, app: -20000, on: '2026-12-10'),
          checkJson('c4', real: -20000, app: -30000, on: '2026-12-05'),
          checkJson('c5', real: -30000, app: 50000, on: '2026-12-02'),
        ],
      );
      for (final (id, words, amount) in [
        ('c1', 'ahead_more', 300),
        ('c2', 'ahead_less', 300),
        ('c3', 'owed_more', 100),
        ('c4', 'owed_less', 100),
        ('c5', 'owed_more', 800),
      ]) {
        await scrollTo(tester, byKey('check-$id'));
        final said = t('accounts.checks.$words', params: {'amount': '\u2066$amount\u2069 ج.م'});
        expect(inside('check-$id', said), findsOneWidget, reason: id);
      }
    });

    testWidgets('a check leads to its correction, not for who cannot see transactions', (tester) async {
      await openPage(tester, checks: [checkJson('c1', correction: 'e1')]);
      await tapKey(tester, 'check-c1');
      expect(find.text(t('transactions.one')), findsOneWidget);
      await tester.pumpWidget(const SizedBox());

      await openPage(
        tester,
        checks: [checkJson('c1', correction: 'e1')],
        permissions: ['accounts.view'],
      );
      await scrollTo(tester, byKey('check-c1'));
      expect(find.descendant(of: byKey('check-c1'), matching: find.byType(InkWell)), findsNothing);
    });

    testWidgets('without any it says so to who can check, and nothing to who only looks', (tester) async {
      await openPage(tester);
      await scrollTo(tester, find.text(t('accounts.checks.empty')));
      await tester.pumpWidget(const SizedBox());
      await openPage(tester, can: false, permissions: viewerRights);
      expect(byKey('account-checks'), findsNothing);
    });

    testWidgets('more of them come a page at a time, and a page that fails can be asked for again', (tester) async {
      var broken = true;
      await openPage(
        tester,
        prepare: (h) => h.api.on(history, (request) {
          if (request.url.queryParameters['cursor'] == null) {
            return FakeApi.jsonResponse(checksJson([checkJson('c1')], next: 'n'));
          }
          return broken
              ? FakeApi.error(500, 'server_error', 'x')
              : FakeApi.jsonResponse(checksJson([checkJson('c1'), checkJson('c2')]));
        }),
      );
      await tapKey(tester, 'checks-more');
      expect(byKey('check-c1'), findsOneWidget);
      expect(byKey('check-c2'), findsNothing);
      broken = false;
      await tapKey(tester, 'checks-more');
      expect(byKey('check-c1'), findsOneWidget);
      expect(byKey('check-c2'), findsOneWidget);
      expect(byKey('checks-more'), findsNothing);
    });

    testWidgets('an error of the list leaves the account there, and can be tried again', (tester) async {
      final h = await openPage(tester, prepare: (h) => h.api.fails(history, 500, 'server_error'));
      expect(byKey('account-balance'), findsOneWidget);
      h.api.json(history, checksJson([checkJson('c1')]));
      await tapVisible(
        tester,
        find.descendant(of: byKey('account-checks'), matching: find.text(t('common.try_again'))),
      );
      expect(byKey('check-c1'), findsOneWidget);
    });

    testWidgets('loading again without an answer keeps what was there, and a refusal does not', (tester) async {
      final h = await openPage(tester, checks: [checkJson('c1')]);
      h.api.on(history, (_) => throw http.ClientException('lost'));
      h.container.read(transactionChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('check-c1'));
      h.api.fails(history, 403, 'forbidden');
      h.container.read(transactionChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(byKey('check-c1'), findsNothing);
    });

    testWidgets('hidden amounts give nothing away, also not which way it went', (tester) async {
      await openPage(
        tester,
        checks: [checkJson('c1', correction: 'e1')],
        prepare: (h) => h.hideBalances(),
      );
      await scrollTo(tester, byKey('check-c1'));
      expect(inside('check-c1', t('accounts.checks.difference')), findsOneWidget);
      expect(inside('check-c1', '1,570'), findsNothing);
      expect(inside('check-c1', '120'), findsNothing);
    });
  });

  group('comparing', () {
    for (final language in ['ar', 'en']) {
      testWidgets('says the difference before it is saved ($language)', (tester) async {
        final h = await openForm(tester, language: language);
        String s(String key, String amount) => t(key, language: language, params: {'amount': amount});
        expect(byKey('check-difference'), findsNothing);
        expect(inside('check-app', '1,450'), findsOneWidget);
        final format = language == 'ar' ? (String n) => '\u2066$n\u2069 ج.م' : (String n) => 'EGP $n';
        await fill(tester, 'check-real', '1570');
        expect(find.text(s('accounts.check.more', format('120'))), findsOneWidget);
        await fill(tester, 'check-real', '1400');
        expect(find.text(s('accounts.check.less', format('50'))), findsOneWidget);
        await fill(tester, 'check-real', '1450');
        expect(inside('check-difference', t('accounts.check.match', language: language)), findsWidgets);
        await fill(tester, 'check-real', '1570');
        await save(tester);
        expect(h.api.lastBody(check), {
          'statement_balance': money(157000),
          'app_balance': money(145000),
          'statement_on': today,
        });
        expect(find.text(t('accounts.check.saved', language: language)), findsOneWidget);
        expect(byKey('check-save'), findsNothing);
      });
    }

    testWidgets('afterwards the account, its checks and the transactions are asked for again', (tester) async {
      final h = await openForm(tester);
      int asked(String route) => h.api.sent(route).length;
      final before = (asked('GET /accounts'), asked(history), asked('GET /transactions'));
      await fill(tester, 'check-real', '1570');
      h.api.json(history, checksJson([checkJson('c1', correction: 'e1')]));
      await save(tester);
      expect(asked('GET /accounts'), greaterThan(before.$1));
      expect(asked(history), greaterThan(before.$2));
      await scrollTo(tester, byKey('check-c1'));
      // The home page is out of sight until now.
      await waitForMessage(tester);
      await goBack(tester);
      expect(asked('GET /transactions'), greaterThan(before.$3));
    });

    testWidgets('nothing typed is not zero, and zero is an amount', (tester) async {
      final h = await openForm(tester);
      await save(tester);
      expect(inside('check-real', t('validation.required')), findsOneWidget);
      expect(h.api.sent(check), isEmpty);
      await fill(tester, 'check-real', '0');
      await save(tester);
      expect(h.api.lastBody(check)['statement_balance'], money(0));
    });

    testWidgets('one that matches says so, and takes neither a category nor a rate', (tester) async {
      final h = await openForm(
        tester,
        prepare: (h) => h.api.json(check, {'data': checkJson('c1', real: 145000)}, status: 201),
      );
      await fill(tester, 'check-real', '1450');
      await tapKey(tester, 'check-more');
      expect(byKey('check-category'), findsNothing);
      await save(tester);
      expect(h.api.lastBody(check).keys, {'statement_balance', 'app_balance', 'statement_on'});
      expect(find.text(t('accounts.check.saved_match')), findsOneWidget);
    });

    testWidgets('an account below zero', (tester) async {
      final h = await openForm(tester, type: 'bank', balance: -5000);
      // It starts the way the app has it.
      await fill(tester, 'check-real', '70');
      await save(tester);
      expect(h.api.lastBody(check)['statement_balance'], money(-7000));
      await openAgain(tester);
      await tapKey(tester, 'check-turn');
      await fill(tester, 'check-real', '70');
      await save(tester);
      expect(h.api.lastBody(check)['statement_balance'], money(7000));
    });

    testWidgets('a card asks what is owed and sends it below zero, or above when the bank owes', (tester) async {
      final h = await openForm(tester, type: 'credit_card', balance: -350000);
      expect(find.text(t('accounts.check.real_card')), findsOneWidget);
      expect(inside('check-app', t('accounts.owed')), findsOneWidget);
      expect(inside('check-app', '-3,500'), findsNothing);
      await fill(tester, 'check-real', '3600');
      // Owing more is money that was spent.
      expect(find.text(t('accounts.check.owed_more', params: {'amount': '\u2066100\u2069 ج.م'})), findsOneWidget);
      await save(tester);
      expect(h.api.lastBody(check)['statement_balance'], money(-360000));
      await openAgain(tester);
      await fill(tester, 'check-real', '20');
      await tapKey(tester, 'check-turn');
      await save(tester);
      expect(h.api.lastBody(check)['statement_balance'], money(2000));
    });

    // Whatever the app has, the question of a card is what the person owes, until they say that the bank owes them.
    for (final (app, bankOwes, real, words, difference) in [
      (-20000, false, -30000, 'owed_more', 100),
      (-50000, false, -30000, 'owed_less', 200),
      (0, false, -30000, 'owed_more', 300),
      (50000, false, -30000, 'owed_more', 800),
      (-20000, true, 30000, 'owed_less', 500),
      (0, true, 30000, 'ahead_more', 300),
      (20000, true, 30000, 'ahead_more', 100),
      (50000, true, 30000, 'ahead_less', 200),
      (50000, false, 0, 'ahead_less', 500),
      (-20000, true, 0, 'owed_less', 200),
    ]) {
      testWidgets('a card with $app in the app, the bank owes: $bankOwes, sends $real', (tester) async {
        final h = await openForm(tester, type: 'credit_card', balance: app);
        expect(tester.widget<AppSwitchRow>(byKey('check-turn')).value, isFalse);
        expect(inside('check-real', t('accounts.check.real_card')), findsOneWidget);
        if (bankOwes) {
          await tapKey(tester, 'check-turn');
          expect(inside('check-real', t('accounts.check.real_card')), findsNothing);
          expect(inside('check-real', t('accounts.check.real_ahead')), findsOneWidget);
        }
        await fill(tester, 'check-real', '${real.abs() ~/ 100}');
        final said = t('accounts.check.$words', params: {'amount': '\u2066$difference\u2069 ج.م'});
        await scrollTo(tester, byKey('check-difference'));
        expect(inside('check-difference', said), findsOneWidget);
        await save(tester);
        expect(h.api.lastBody(check), {
          'statement_balance': money(real),
          'app_balance': money(app),
          'statement_on': today,
        });
      });
    }

    testWidgets('another day compares with the balance of that day', (tester) async {
      final h = await openForm(
        tester,
        prepare: (h) => h.api.on(onDay, (request) {
          final on = request.url.queryParameters['on'];
          return FakeApi.jsonResponse(on == null ? dayJson(145000) : dayJson(100000, on: on));
        }),
      );
      await tapKey(tester, 'check-day');
      await tester.tap(find.text('15').last);
      await tester.pumpAndSettle();
      await tester.tap(find.byType(TextButton).last);
      await tester.pumpAndSettle();
      expect(h.api.sent(onDay).last.url.queryParameters['on'], '2026-12-15');
      await fill(tester, 'check-real', '1000');
      expect(inside('check-difference', t('accounts.check.match')), findsWidgets);
      await save(tester);
      expect(h.api.lastBody(check)['statement_on'], '2026-12-15');
      expect(h.api.lastBody(check)['app_balance'], money(100000));
    });

    testWidgets('today is the day of the workspace, which can be another one than on the phone', (tester) async {
      final h = await openForm(tester, prepare: (h) => h.api.json(onDay, dayJson(145000, on: '2026-12-21')));
      await fill(tester, 'check-real', '1450');
      await save(tester);
      expect(h.api.lastBody(check)['statement_on'], '2026-12-21');
    });

    testWidgets('a category of the fitting kind and a note go with it', (tester) async {
      final h = await openForm(tester);
      await fill(tester, 'check-real', '1400');
      await tapKey(tester, 'check-more');
      await tapKey(tester, 'check-category');
      await tapText(tester, 'البيت');
      await fill(tester, 'check-note', ' بعد العد ');
      // More than the app has is an income: the category of an expense does not go with it.
      await fill(tester, 'check-real', '1500');
      expect(inside('check-category', t('categories.pick_none')), findsOneWidget);
      await fill(tester, 'check-real', '1400');
      await save(tester);
      expect(h.api.lastBody(check), containsPair('category_id', 'home'));
      expect(h.api.lastBody(check), containsPair('note', 'بعد العد'));
    });

    testWidgets('one that waits for approval is no error', (tester) async {
      await openForm(
        tester,
        prepare: (h) => h.api.json(check, {'data': checkJson('c1', correction: 'e3', status: 'pending')}, status: 201),
      );
      await fill(tester, 'check-real', '1570');
      await save(tester);
      expect(find.text(t('accounts.check.saved_waiting')), findsOneWidget);
    });

    testWidgets('the largest amounts keep every digit', (tester) async {
      final h = await openForm(tester, balance: -999999999999999, type: 'bank');
      await tapKey(tester, 'check-turn');
      await fill(tester, 'check-real', '9999999999999.99');
      await save(tester);
      expect(h.api.lastBody(check)['statement_balance'], money(999999999999999));
      expect(h.api.lastBody(check)['app_balance'], money(-999999999999999));
    });

    testWidgets('hidden amounts have to be shown first, and nothing typed is lost', (tester) async {
      final h = await openForm(tester, prepare: (h) => h.hideBalances());
      expect(find.text(t('accounts.check.hidden')), findsOneWidget);
      expect(byKey('check-save'), findsNothing);
      await tapKey(tester, 'check-show');
      await fill(tester, 'check-real', '1570');
      h.container.read(balanceHiddenProvider.notifier).toggle();
      await tester.pumpAndSettle();
      expect(find.textContaining('120', findRichText: true), findsNothing);
      await tapKey(tester, 'check-show');
      await save(tester);
      expect(h.api.lastBody(check)['statement_balance'], money(157000));
    });
  });

  group('what stands against it', () {
    testWidgets('a correction that still waits: a link to it and no form', (tester) async {
      final h = await openForm(tester, prepare: (h) => h.api.json(onDay, dayJson(145000, waiting: 'e3')));
      expect(byKey('check-waiting'), findsOneWidget);
      expect(byKey('check-real'), findsNothing);
      expect(byKey('check-save'), findsNothing);
      // Once it is recorded, the form is there.
      await tapText(tester, t('accounts.check.waiting_open'));
      h.api.json(onDay, dayJson(190000));
      await tapKey(tester, 'entry-post');
      await tester.pumpAndSettle();
      if (find.byType(AlertDialog).evaluate().isNotEmpty) await tapText(tester, t('transactions.post'));
      await waitForMessage(tester);
      await goBack(tester);
      expect(byKey('check-real'), findsOneWidget);
      expect(inside('check-app', '1,900'), findsOneWidget);
    });

    testWidgets('it names the day and the amount of the correction, which stays hidden with the others', (
      tester,
    ) async {
      final h = await openForm(
        tester,
        prepare: (h) =>
            h.api.json(onDay, dayJson(145000, waiting: 'e3', waitingDay: '2026-12-15', waitingAmount: -12000)),
      );
      String said(String amount) =>
          t('accounts.check.waiting_of', params: {'date': '15 ديسمبر 2026', 'amount': '\u2066$amount\u2069 ج.م'});
      expect(find.text(said('120')), findsOneWidget);
      h.container.read(balanceHiddenProvider.notifier).toggle();
      await tester.pumpAndSettle();
      expect(find.text(said('••••')), findsOneWidget);
    });

    testWidgets('one that started to wait in the meantime', (tester) async {
      await openForm(
        tester,
        prepare: (h) => h.api.on(check, (_) {
          h.api.json(onDay, dayJson(145000, waiting: 'e3'));
          return FakeApi.error(409, 'adjustment_pending', 'x', {'transaction_id': 'e3'});
        }),
      );
      await fill(tester, 'check-real', '1570');
      await save(tester);
      expect(byKey('check-waiting'), findsOneWidget);
    });

    testWidgets('another balance in the meantime is shown, and only the person sends again', (tester) async {
      final h = await openForm(
        tester,
        prepare: (h) => h.api.fails(check, 409, 'balance_changed', details: {'app_balance': money(150000)}),
      );
      await fill(tester, 'check-real', '1570');
      await save(tester);
      expect(byKey('check-changed'), findsOneWidget);
      expect(inside('check-difference', '70'), findsOneWidget);
      expect(h.api.sent(check), hasLength(1));
      h.api.json(check, {'data': checkJson('c1', correction: 'e1')}, status: 201);
      await save(tester);
      expect(h.api.lastBody(check)['app_balance'], money(150000));
      expect(h.keysOf(check).toSet(), hasLength(2));
    });

    testWidgets('a rate is asked for only when the API knows none', (tester) async {
      final h = await openForm(
        tester,
        currency: 'USD',
        type: 'bank',
        balance: 45000,
        prepare: (h) =>
            h.api.fails(check, 422, 'exchange_rate_missing', details: {'base': 'EGP', 'quote': 'USD', 'on': today}),
      );
      await fill(tester, 'check-real', '500');
      expect(byKey('entry-rate-type'), findsNothing);
      await save(tester);
      expect(find.text(t('transactions.rate_needed')), findsOneWidget);
      await tapKey(tester, 'entry-rate-type');
      await fill(tester, 'entry-rate', '55.10');
      h.api.json(check, {'data': checkJson('c1', correction: 'e1')}, status: 201);
      await save(tester);
      expect(h.api.lastBody(check)['fx_typed'], {'rate': '55.1', 'per': 'USD'});
    });

    testWidgets('the messages of the API stand at their fields, also of a folded one', (tester) async {
      await openForm(
        tester,
        prepare: (h) => h.api.fails(
          check,
          422,
          'validation_failed',
          details: {
            'fields': {
              'statement_balance.amount': ['رسالة المبلغ'],
              'statement_on': ['رسالة اليوم'],
              'note': ['رسالة الملاحظة'],
            },
          },
        ),
      );
      await fill(tester, 'check-real', '1570');
      await save(tester);
      for (final message in ['رسالة المبلغ', 'رسالة اليوم', 'رسالة الملاحظة', t('accounts.error.check')]) {
        await scrollTo(tester, find.text(message));
      }
    });

    testWidgets('an account that went to the archive', (tester) async {
      await openForm(tester, prepare: (h) => h.api.fails(check, 409, 'account_is_archived'));
      await fill(tester, 'check-real', '1570');
      await save(tester);
      expect(find.text(t('accounts.check.error.archived')), findsOneWidget);
    });

    testWidgets('no balance to compare with is an error that can be tried again', (tester) async {
      final h = await openForm(tester, prepare: (h) => h.api.fails(onDay, 500, 'server_error'));
      expect(byKey('check-save'), findsNothing);
      h.api.json(onDay, dayJson(145000));
      await tapText(tester, t('common.try_again'));
      expect(byKey('check-save'), findsOneWidget);
    });
  });

  group('a lost answer', () {
    testWidgets('may have saved it: the same again has the same key, also when the balance has moved', (tester) async {
      final h = await openForm(
        tester,
        prepare: (h) => h.api.on(check, (_) {
          // It was recorded: the app has the real balance now.
          h.api.json(onDay, dayJson(157000));
          throw http.ClientException('lost');
        }),
      );
      final asked = h.api.sent('GET /accounts').length;
      await fill(tester, 'check-real', '1570');
      await save(tester);
      expect(find.text(t('transactions.error.maybe_added')), findsOneWidget);
      expect(h.api.sent('GET /accounts').length, greaterThan(asked));
      h.api.json(check, {'data': checkJson('c1', correction: 'e1')}, status: 201);
      await save(tester);
      final sent = h.api.sent(check);
      expect(sent.first.body, sent.last.body);
      expect(h.keysOf(check).toSet(), hasLength(1));
      expect(byKey('check-save'), findsNothing);
    });

    testWidgets('an answer nobody can read is one too, and it can be sent as new on purpose', (tester) async {
      final h = await openForm(tester, prepare: (h) => h.api.json(check, {'data': <String, dynamic>{}}, status: 201));
      await fill(tester, 'check-real', '1570');
      await save(tester);
      expect(find.text(t('transactions.error.maybe_added_new')), findsOneWidget);
      // It was recorded after all: what the app had goes with it, so it is not recorded twice.
      h.api.fails(check, 409, 'balance_changed', details: {'app_balance': money(157000)});
      await tapKey(tester, 'unsure-again');
      expect(h.keysOf(check).toSet(), hasLength(2));
      expect(h.api.lastBody(check)['app_balance'], money(145000));
      expect(inside('check-difference', t('accounts.check.match')), findsWidgets);
    });
  });

  group('leaving', () {
    testWidgets('asks before what was typed is gone', (tester) async {
      await openForm(tester);
      await goBack(tester);
      expect(byKey('check-save'), findsNothing);
      await openAgain(tester);
      await fill(tester, 'check-real', '1');
      await goBack(tester);
      expect(find.text(t('leave.title')), findsOneWidget);
    });

    testWidgets('while it is saved: the answer is still said', (tester) async {
      final answer = Completer<http.Response>();
      await openForm(tester, prepare: (h) => h.api.on(check, (_) => answer.future));
      await fill(tester, 'check-real', '1570');
      await tester.tap(byKey('check-save'));
      await tester.pump();
      await tester.tap(find.byType(BackButton).hitTestable());
      await tester.pump(const Duration(seconds: 1));
      await tester.tap(find.text(t('leave.go')).last);
      await tester.pump(const Duration(seconds: 1));
      answer.complete(FakeApi.error(500, 'server_error', 'x'));
      await tester.pumpAndSettle();
      expect(find.text(t('accounts.check.error.maybe_saved')), findsOneWidget);
    });

    testWidgets('another workspace closes it: nothing typed is sent there and a late answer is not said', (
      tester,
    ) async {
      final answer = Completer<http.Response>();
      final h = await openForm(tester, prepare: (h) => h.api.on(check, (_) => answer.future));
      await fill(tester, 'check-real', '1570');
      await tester.tap(byKey('check-save'));
      await tester.pump();
      final asked = (h.api.sent(onDay).length, h.api.sent(history).length);
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('check-real'), findsNothing);
      answer.complete(FakeApi.jsonResponse({'data': checkJson('c1', correction: 'e1')}, 201));
      await tester.pumpAndSettle();
      expect(find.text(t('accounts.check.saved')), findsNothing);
      // Nothing about the account is asked in the other workspace.
      expect((h.api.sent(onDay).length, h.api.sent(history).length), asked);
    });
  });
}

/// Opens the form again from the page of the account.
Future<void> openAgain(WidgetTester tester) async {
  await waitForMessage(tester);
  await tapKey(tester, 'account-check');
}
