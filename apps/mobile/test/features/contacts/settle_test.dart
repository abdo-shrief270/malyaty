import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/contacts/presentation/dues_screen.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import '../transactions/support.dart';
import 'support.dart' show dueJson, dueRights, pageJson, totalsJson;

const settle = 'POST /dues/d1/settle';
const one = 'GET /dues/d1';
const rights = [...allRights, ...dueRights];

Map<String, dynamic> paymentJson(
  String id, {
  int amount = 100000,
  String on = today,
  String status = 'posted',
  bool hidden = false,
  String? transaction = 'e2',
  bool remove = true,
}) => {
  'id': id,
  'amount': money(amount),
  'occurred_on': on,
  'status': status,
  'is_hidden': hidden,
  'transaction_id': hidden ? null : transaction,
  'created_by': hidden ? null : {'id': '01USER', 'name': 'Sara Adel'},
  'created_at': '2026-12-22T10:00:00Z',
  'can': {'remove': remove},
};

/// Every feature, and an API that knows the due `d1`: 5,000.00 with Mona.
class DuesHarness extends EntriesHarness {
  DuesHarness({super.language, super.permissions = rights, Map<String, dynamic>? due}) {
    this.due = due ?? dueJson('d1', settle: true, payments: const []);
    api
      ..on(one, (_) => FakeApi.jsonResponse({'data': this.due}))
      ..on(
        'GET /dues',
        (r) => FakeApi.jsonResponse(
          pageJson(
            r.headers['X-Workspace-Id'] == '01WSHOME' &&
                    r.url.queryParameters['filter[direction]'] == this.due['direction']
                ? [
                    {...this.due}..remove('payments'),
                  ]
                : const [],
            totals: totalsJson(),
          ),
        ),
      )
      ..on(settle, pay);
  }

  late Map<String, dynamic> due;

  /// Nobody else is in the workspace.
  bool alone = false;

  @override
  Map<String, dynamic> capabilities(String workspace) => {
    ...super.capabilities(workspace),
    'limits': {
      'members': {'used': alone ? 1 : 2, 'limit': null, 'period': null},
    },
  };

  /// By key, as the real one: the same key pays once.
  final _paid = <String, String>{};

  int get payments => _paid.length;

  http.Response pay(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = _paid.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final id = 'p${_paid.length + 1}';
      final waits = body['status'] == 'pending';
      int now(String key) => (due[key] as Map)['amount'] as int;
      final amount = (body['amount'] as Map?)?['amount'] as int? ?? now('remaining') - now('waiting');
      final settled = now('settled') + (waits ? 0 : amount);
      final waiting = now('waiting') + (waits ? amount : 0);
      final left = now('amount') - settled - waiting;
      due = {
        ...due,
        'settled': money(settled),
        'waiting': money(waiting),
        'remaining': money(now('amount') - settled),
        'status': settled == now('amount')
            ? 'settled'
            : settled == 0
            ? 'open'
            : 'partial',
        'payments': [
          paymentJson(
            id,
            amount: amount,
            status: waits ? 'pending' : 'posted',
            transaction: body['transaction_id'] as String? ?? 'e2',
          ),
          ...due['payments'] as List,
        ],
        'can': {...due['can'] as Map, 'settle': left > 0},
      };
      return id;
    });
    return FakeApi.jsonResponse({
      'data': due,
      'meta': {'payment_id': id},
    }, 201);
  }
}

void main() {
  Future<DuesHarness> openPage(
    WidgetTester tester, {
    String language = 'ar',
    List<String> permissions = rights,
    Map<String, dynamic>? due,
    void Function(DuesHarness h)? prepare,
  }) async {
    final h = DuesHarness(language: language, permissions: permissions, due: due);
    prepare?.call(h);
    await h.start(tester, (context) => openDue(context, 'd1'));
    return h;
  }

  Future<DuesHarness> openForm(
    WidgetTester tester, {
    String language = 'ar',
    Map<String, dynamic>? due,
    void Function(DuesHarness h)? prepare,
  }) async {
    final h = await openPage(tester, language: language, due: due, prepare: prepare);
    await tapKey(tester, 'due-settle');
    return h;
  }

  Finder amount() => find.byWidgetPredicate(
    (widget) => widget.key is ValueKey<String> && (widget.key! as ValueKey<String>).value.startsWith('payment-amount '),
  );
  Finder paid(String currency) => byKey('payment-paid $currency');
  Future<void> enter(WidgetTester tester, Finder field, String text) async {
    await scrollTo(tester, field);
    await tester.enterText(find.descendant(of: field, matching: find.byType(TextField)), text);
    await tester.pumpAndSettle();
  }

  Future<void> save(WidgetTester tester) => tapKey(tester, 'payment-save');
  Future<void> chooseAccount(WidgetTester tester, String name) async {
    await tapKey(tester, 'payment-account');
    await tapText(tester, name);
  }

  /// A text by its words, without the marks around its amounts.
  String plain(String text) => text.replaceAll(RegExp('[\u2066\u2069]'), '');
  Finder said(String words) => find.byWidgetPredicate(
    (widget) => widget is Text && widget.data != null && plain(widget.data!) == words,
    description: words,
  );

  String text(String key, String amount, {String language = 'ar'}) =>
      t(key, language: language, params: {'amount': language == 'ar' ? '\u2066$amount\u2069 ج.م' : 'EGP $amount'});

  group('the page of a due', () {
    for (final (direction, words) in [('receivable', 'dues.pay.receivable'), ('payable', 'dues.pay.payable')]) {
      testWidgets('the button says which way the money goes: $direction', (tester) async {
        await openPage(tester, due: dueJson('d1', direction: direction, settle: true));
        expect(inside('due-settle', t(words)), findsOneWidget);
      });
    }

    testWidgets('is only offered when it can be done', (tester) async {
      await openPage(tester, due: dueJson('d1'));
      expect(byKey('due-settle'), findsNothing);
    });

    for (final language in ['ar', 'en']) {
      testWidgets('says paid, waiting and left with their amounts, and every payment ($language)', (tester) async {
        await openPage(
          tester,
          language: language,
          due: dueJson(
            'd1',
            settled: 100000,
            waiting: 50000,
            status: 'partial',
            settle: true,
            payments: [
              paymentJson('p1', on: '2026-12-20'),
              paymentJson('p2', amount: 50000, status: 'pending'),
              paymentJson('p3', amount: 30000, status: 'void'),
              paymentJson('p4', amount: 20000, hidden: true, remove: false),
            ],
          ),
        );
        String s(String key) => t(key, language: language);
        Finder row(String label, String value) => find.ancestor(
          of: find.textContaining(value, findRichText: true),
          matching: find.ancestor(of: find.text(s(label)), matching: find.byType(MergeSemantics)),
        );
        for (final (label, value) in [('dues.paid', '1,000'), ('dues.waiting', '500'), ('dues.left', '3,500')]) {
          await scrollTo(tester, find.text(s(label)).first);
          expect(row(label, value), findsWidgets, reason: label);
        }
        await scrollTo(tester, byKey('payment-p4'));
        expect(inside('payment-p2', s('dues.payment.waiting')), findsOneWidget);
        expect(inside('payment-p3', s('dues.payment.cancelled')), findsOneWidget);
        expect(inside('payment-p4', s('dues.payment.hidden_in')), findsOneWidget);
        expect(byKey('payment-remove-p4'), findsNothing);
        expect(find.descendant(of: byKey('payment-p4'), matching: find.byType(InkWell)), findsNothing);
        expect(tester.takeException(), isNull);
        await tapKey(tester, 'payment-p1');
        expect(find.text(s('transactions.one')), findsOneWidget);
      });
    }

    testWidgets('words are left out when their amount is zero', (tester) async {
      await openPage(tester);
      expect(find.text(t('dues.paid')), findsNothing);
      expect(find.text(t('dues.waiting')), findsNothing);
      expect(byKey('due-payments'), findsNothing);
    });

    testWidgets('a payment is taken off after a question, and what is owed is asked for again', (tester) async {
      final h = await openPage(
        tester,
        due: dueJson('d1', settled: 100000, status: 'partial', settle: true, payments: [paymentJson('p1')]),
      );
      h.api.on('DELETE /dues/d1/payments/p1', (_) {
        h.due = dueJson('d1', settle: true, payments: const []);
        return http.Response('', 204);
      });
      await tapKey(tester, 'payment-remove-p1');
      expect(find.text(text('dues.payment.remove_help', '1,000')), findsOneWidget);
      await tapText(tester, t('common.cancel'));
      expect(h.api.sent('DELETE /dues/d1/payments/p1'), isEmpty);
      int asked(String route) => h.api.sent(route).length;
      final before = (asked('GET /accounts'), asked('GET /transactions'));
      await tapKey(tester, 'payment-remove-p1');
      await tapText(tester, t('dues.payment.remove'));
      expect(find.text(t('dues.payment.removed')), findsOneWidget);
      expect(byKey('due-payments'), findsNothing);
      await goBack(tester);
      expect(asked('GET /accounts'), greaterThan(before.$1));
      expect(asked('GET /transactions'), greaterThan(before.$2));
    });

    for (final (status, key) in [
      ('pending', 'dues.payment.remove_help_waiting'),
      ('draft', 'dues.payment.remove_help_waiting'),
      ('void', 'dues.payment.remove_help_cancelled'),
    ]) {
      testWidgets('taking off one that is $status says what that does', (tester) async {
        await openPage(
          tester,
          due: dueJson('d1', payments: [paymentJson('p1', status: status)]),
        );
        await tapKey(tester, 'payment-remove-p1');
        expect(find.text(text(key, '1,000')), findsOneWidget);
      });
    }

    for (final (direction, key) in [('receivable', 'dues.payment.hidden_in'), ('payable', 'dues.payment.hidden_out')]) {
      testWidgets('one in a private account of somebody else says which way it went: $direction', (tester) async {
        await openPage(
          tester,
          due: dueJson('d1', direction: direction, payments: [paymentJson('p1', hidden: true, remove: false)]),
        );
        await scrollTo(tester, byKey('payment-p1'));
        expect(inside('payment-p1', t(key)), findsOneWidget);
      });
    }

    testWidgets('taking one off: gone already is as wanted; a lost answer loads again and says so', (tester) async {
      final h = await openPage(
        tester,
        due: dueJson('d1', settled: 100000, status: 'partial', settle: true, payments: [paymentJson('p1')]),
      );
      h.api.on('DELETE /dues/d1/payments/p1', (_) => throw http.ClientException('lost'));
      final asked = h.api.sent(one).length;
      await tapKey(tester, 'payment-remove-p1');
      await tapText(tester, t('dues.payment.remove'));
      await scrollTo(tester, find.text(t('contacts.error.maybe_done')));
      expect(h.api.sent(one).length, greaterThan(asked));
      h.api.fails('DELETE /dues/d1/payments/p1', 404, 'not_found');
      await tapKey(tester, 'payment-remove-p1');
      await tapText(tester, t('dues.payment.remove'));
      expect(find.text(t('dues.payment.removed')), findsOneWidget);
    });

    testWidgets('a transaction that is cancelled elsewhere loads the due again', (tester) async {
      final h = await openPage(
        tester,
        due: dueJson('d1', settled: 100000, status: 'partial', settle: true, payments: [paymentJson('p1')]),
      );
      h.due = dueJson('d1', settle: true, payments: [paymentJson('p1', status: 'void')]);
      h.container.read(transactionChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('payment-p1'));
      expect(inside('payment-p1', t('dues.payment.cancelled')), findsOneWidget);
    });

    testWidgets('somebody who only looks sees the payments without a button or a way further', (tester) async {
      await openPage(
        tester,
        permissions: ['dues.view', 'contacts.view'],
        due: dueJson(
          'd1',
          settled: 100000,
          status: 'partial',
          update: false,
          payments: [paymentJson('p1', hidden: true, remove: false)],
        ),
      );
      await scrollTo(tester, byKey('payment-p1'));
      // The API hides every payment from this role: that says nothing about whose account it was.
      expect(inside('payment-p1', t('dues.payment.not_shown')), findsOneWidget);
      expect(inside('payment-p1', t('dues.payment.hidden_in')), findsNothing);
      expect(byKey('due-settle'), findsNothing);
      expect(byKey('payment-remove-p1'), findsNothing);
    });

    testWidgets('the whole amount cannot go below what is paid and what waits', (tester) async {
      final h = await openPage(tester, due: dueJson('d1', settled: 100000, waiting: 50000, status: 'partial'));
      await tapKey(tester, 'due-edit');
      await fill(tester, 'due-amount', '1200');
      await tapKey(tester, 'due-save');
      expect(find.text(text('dues.amount_below', '1,500')), findsOneWidget);
      expect(h.api.sent('PATCH /dues/d1'), isEmpty);
    });

    testWidgets('a due somebody is paying right now', (tester) async {
      await openPage(tester, prepare: (h) => h.api.fails('DELETE /dues/d1', 409, 'due_busy'));
      await tapKey(tester, 'due-delete');
      await tapText(tester, t('dues.delete'));
      await scrollTo(tester, find.text(t('dues.error.busy')));
    });
  });

  group('the list', () {
    testWidgets('pays from the row, and the row and the totals follow', (tester) async {
      final h = DuesHarness();
      await h.start(
        tester,
        (context) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const DuesScreen())),
      );
      final asked = h.api.sent('GET /dues').length;
      await tapKey(tester, 'settle-d1');
      await enter(tester, amount(), '1000');
      await save(tester);
      expect(h.api.sent('GET /dues').length, greaterThan(asked));
      await scrollTo(tester, byKey('due-d1'));
      expect(inside('due-d1', '4,000'), findsOneWidget);
      expect(inside('due-d1', t('dues.partly')), findsOneWidget);
    });

    testWidgets('has no such button without the right', (tester) async {
      final h = DuesHarness(due: dueJson('d1', waiting: 500000));
      await h.start(
        tester,
        (context) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const DuesScreen())),
      );
      expect(byKey('settle-d1'), findsNothing);
      expect(inside('due-d1', t('dues.payment_waiting')), findsOneWidget);
    });
  });

  group('recording a payment', () {
    for (final language in ['ar', 'en']) {
      testWidgets('all that can be paid is filled in, and what stays owed names what waits ($language)', (
        tester,
      ) async {
        final h = await openForm(
          tester,
          language: language,
          due: dueJson('d1', settled: 100000, waiting: 50000, status: 'partial', settle: true, payments: const []),
        );
        expect(find.descendant(of: amount(), matching: find.text('3,500')), findsOneWidget);
        expect(
          said(
            language == 'ar'
                ? 'يبقى 500 ج.م مستحقًا بعدها. كله في الانتظار.'
                : 'EGP 500 stays owed after this. All of it is waiting to be counted.',
          ),
          findsOneWidget,
        );
        await enter(tester, amount(), '1500');
        expect(
          said(
            language == 'ar'
                ? 'يبقى 2,500 ج.م مستحقًا بعدها. منه 500 ج.م في الانتظار.'
                : 'EGP 2,500 stays owed after this. EGP 500 of it is waiting to be counted.',
          ),
          findsOneWidget,
        );
        await save(tester);
        expect(h.api.lastBody(settle), {'account_id': 'cash', 'amount': money(150000), 'status': 'posted'});
        // The same number as before it was saved.
        expect(
          said(
            language == 'ar'
                ? 'تم تسجيلها. ما زال 2,500 ج.م مستحقًا. منه 500 ج.م في الانتظار.'
                : 'It is recorded. EGP 2,500 is still owed. EGP 500 of it is waiting to be counted.',
          ),
          findsOneWidget,
        );
        expect(byKey('payment-save'), findsNothing);
        await waitForMessage(tester);
        await scrollTo(tester, byKey('payment-p1'));
      });
    }

    testWidgets('all of it at once', (tester) async {
      final h = await openForm(tester);
      expect(find.text(t('dues.stays_none.after')), findsOneWidget);
      await save(tester);
      expect(h.api.lastBody(settle)['amount'], money(500000));
      expect(find.text('${t('dues.pay.done')} ${t('dues.stays_none.now')}'), findsOneWidget);
      expect(byKey('due-settle'), findsNothing);
    });

    testWidgets('the accounts and the transactions are asked for again', (tester) async {
      final h = await openForm(tester);
      int asked(String route) => h.api.sent(route).length;
      final before = (asked('GET /accounts'), asked('GET /transactions'));
      await save(tester);
      await waitForMessage(tester);
      await goBack(tester);
      expect(asked('GET /accounts'), greaterThan(before.$1));
      expect(asked('GET /transactions'), greaterThan(before.$2));
    });

    testWidgets('the answer stays on the screen when loading again afterwards fails', (tester) async {
      final h = await openForm(tester);
      await enter(tester, amount(), '1500');
      h.api.on(one, (_) => throw http.ClientException('lost'));
      await save(tester);
      await waitForMessage(tester);
      await scrollTo(tester, byKey('payment-p1'));
      expect(find.textContaining('3,500', findRichText: true), findsWidgets);
    });

    testWidgets('the balance with the contact is asked for again', (tester) async {
      final h = DuesHarness();
      await h.start(tester, (context) => openContact(context, 'mona'));
      openDue(tester.element(find.byType(ListView).last), 'd1');
      await tester.pumpAndSettle();
      await tapKey(tester, 'due-settle');
      final asked = h.api.sent('GET /contacts/mona').length;
      await save(tester);
      await waitForMessage(tester);
      await goBack(tester);
      expect(h.api.sent('GET /contacts/mona').length, greaterThan(asked));
    });

    testWidgets('more than is left is said at once and not sent', (tester) async {
      final h = await openForm(tester);
      await enter(tester, amount(), '5000.01');
      expect(find.text(text('dues.pay.too_much', '5,000')), findsOneWidget);
      await save(tester);
      expect(h.api.sent(settle), isEmpty);
      await enter(tester, amount(), '');
      await save(tester);
      expect(find.text(t('validation.required')), findsOneWidget);
      await enter(tester, amount(), '0');
      await save(tester);
      expect(find.text(t('dues.amount_positive')), findsOneWidget);
      expect(h.api.sent(settle), isEmpty);
    });

    testWidgets('what somebody else paid in the meantime is taken off, unless an amount was typed', (tester) async {
      await openPage(tester).then((h) async {
        h.due = dueJson('d1', settled: 200000, status: 'partial', settle: true, payments: const []);
        await tapKey(tester, 'due-settle');
        h.container.read(contactsChangesProvider.notifier).reload();
        await tester.pumpAndSettle();
        expect(find.descendant(of: amount(), matching: find.text('3,000')), findsOneWidget);
        await enter(tester, amount(), '2500');
        h.due = dueJson('d1', settled: 300000, status: 'partial', settle: true, payments: const []);
        h.container.read(contactsChangesProvider.notifier).reload();
        await tester.pumpAndSettle();
        expect(find.descendant(of: amount(), matching: find.text('2500')), findsOneWidget);
        expect(find.text(text('dues.pay.too_much', '2,000')), findsOneWidget);
      });
    });

    testWidgets('a private account says what the others see', (tester) async {
      await openForm(tester);
      expect(byKey('payment-private'), findsNothing);
      await chooseAccount(tester, 'محفظة الهاتف');
      await scrollTo(tester, byKey('payment-private'));
      expect(find.text(t('dues.pay.private')), findsOneWidget);
    });

    testWidgets('a private account says nothing of others to who is alone', (tester) async {
      await openForm(tester, prepare: (h) => h.alone = true);
      await chooseAccount(tester, 'محفظة الهاتف');
      expect(byKey('payment-private'), findsNothing);
    });

    testWidgets('an account in another currency asks for what moved there', (tester) async {
      final h = await openForm(
        tester,
        due: dueJson('d1', direction: 'payable', settle: true, payments: const []),
      );
      await chooseAccount(tester, 'توفير بالدولار');
      expect(find.text(t('dues.pay.moved_out')), findsOneWidget);
      await save(tester);
      expect(h.api.sent(settle), isEmpty);
      await enter(tester, paid('USD'), '100');
      expect(inside('unit-price', '50'), findsOneWidget);
      await save(tester);
      expect(h.api.lastBody(settle), {
        'account_id': 'dollars',
        'amount': money(500000),
        'paid': money(10000, 'USD'),
        'status': 'posted',
      });
    });

    testWidgets('back in the currency of the due nothing else is asked or sent', (tester) async {
      final h = await openForm(tester);
      await chooseAccount(tester, 'توفير بالدولار');
      await enter(tester, paid('USD'), '100');
      await chooseAccount(tester, 'حساب الراتب');
      expect(paid('USD'), findsNothing);
      await save(tester);
      expect(h.api.lastBody(settle), isNot(contains('paid')));
      expect(h.api.lastBody(settle)['account_id'], 'salary');
    });

    testWidgets('a day that has not come waits, and says so before', (tester) async {
      final h = await openForm(tester);
      expect(byKey('payment-ahead'), findsNothing);
      await tapKey(tester, 'payment-day');
      await tester.tap(find.text('25').last);
      await tester.pumpAndSettle();
      await tester.tap(find.byType(TextButton).last);
      await tester.pumpAndSettle();
      expect(byKey('payment-ahead'), findsOneWidget);
      // Until then nothing of it is paid.
      expect(said('يبقى 5,000 ج.م مستحقًا بعدها. كله في الانتظار.'), findsOneWidget);
      await enter(tester, amount(), '2000');
      expect(said('يبقى 5,000 ج.م مستحقًا بعدها. منه 2,000 ج.م في الانتظار.'), findsOneWidget);
      await save(tester);
      expect(h.api.lastBody(settle), containsPair('status', 'pending'));
      expect(h.api.lastBody(settle), containsPair('occurred_on', '2026-12-25'));
      expect(
        said('${t('transactions.added_waiting')} ما زال 5,000 ج.م مستحقًا. منه 2,000 ج.م في الانتظار.'),
        findsOneWidget,
      );
      await waitForMessage(tester);
      await scrollTo(tester, byKey('payment-p1'));
      expect(inside('payment-p1', t('dues.payment.waiting')), findsOneWidget);
    });

    testWidgets('one that waits for approval is no error', (tester) async {
      await openForm(
        tester,
        prepare: (h) => h.api.json(settle, {
          'data': dueJson('d1', waiting: 500000, payments: [paymentJson('p1', amount: 500000, status: 'pending')]),
          'meta': {'payment_id': 'p1'},
        }, status: 201),
      );
      await save(tester);
      expect(said('${t('transactions.needs_approval')} ما زال 5,000 ج.م مستحقًا. كله في الانتظار.'), findsOneWidget);
    });

    testWidgets('a category of the fitting kind and what it was for', (tester) async {
      final h = await openForm(
        tester,
        due: dueJson('d1', direction: 'payable', settle: true, payments: const []),
      );
      await tapKey(tester, 'payment-more');
      await tapKey(tester, 'payment-category');
      await tapText(tester, 'البيت');
      await fill(tester, 'payment-description', ' قسط السيارة ');
      await save(tester);
      expect(h.api.lastBody(settle), containsPair('category_id', 'home'));
      expect(h.api.lastBody(settle), containsPair('description', 'قسط السيارة'));
    });

    testWidgets('a rate is asked for only when the API knows none', (tester) async {
      final h = await openForm(
        tester,
        prepare: (h) => h.api.fails(settle, 422, 'exchange_rate_missing', details: {'on': today}),
      );
      await chooseAccount(tester, 'توفير بالدولار');
      await enter(tester, paid('USD'), '100');
      expect(byKey('entry-rate-type'), findsNothing);
      await save(tester);
      await scrollTo(tester, find.text(t('transactions.rate_needed')));
      await tapKey(tester, 'entry-rate-type');
      await fill(tester, 'entry-rate', '50');
      h.api.on(settle, h.pay);
      await save(tester);
      expect(h.api.lastBody(settle)['fx_typed'], {'rate': '50', 'per': 'USD'});
    });

    testWidgets('hidden amounts stay hidden, and all of it can be paid without showing them', (tester) async {
      final h = await openForm(tester, prepare: (h) => h.hideBalances());
      expect(byKey('payment-amount-hidden'), findsOneWidget);
      expect(find.textContaining('5,000', findRichText: true), findsNothing);
      await save(tester);
      expect(h.api.lastBody(settle)['amount'], money(500000));
    });

    testWidgets('the largest amount keeps every digit', (tester) async {
      final h = await openForm(tester, due: dueJson('d1', amount: 999999999999999, settle: true, payments: const []));
      await save(tester);
      expect(h.api.lastBody(settle)['amount'], money(999999999999999));
    });

    for (final (code, details, message) in [
      (
        'due_over_settled',
        {'remaining': money(120000)},
        t('dues.pay.too_much', params: {'amount': '\u20661,200\u2069 ج.م'}),
      ),
      ('due_over_settled', {'remaining': money(0)}, t('dues.pay.nothing_left')),
      ('due_cancelled', <String, Object?>{}, t('dues.error.cancelled')),
      ('due_changed', <String, Object?>{}, t('dues.error.changed')),
      ('contact_is_archived', <String, Object?>{}, t('dues.error.contact_archived')),
      ('due_currency_mismatch', <String, Object?>{}, t('dues.error.currency')),
      ('balance_out_of_range', <String, Object?>{}, t('transactions.error.balance')),
    ]) {
      testWidgets('refused with $code ${details.isEmpty ? '' : '$details'}', (tester) async {
        final h = await openForm(tester, prepare: (h) => h.api.fails(settle, 409, code, details: details));
        final asked = h.api.sent(one).length;
        await save(tester);
        await scrollTo(tester, find.text(message));
        if (code == 'due_over_settled') expect(byKey('payment-stays'), findsNothing);
        // What is on the screen was old.
        expect(h.api.sent(one).length, greaterThan(asked));
        expect(h.api.sent(settle), hasLength(1));
      });
    }

    testWidgets('the messages of the API stand at their fields, also of a folded one', (tester) async {
      await openForm(
        tester,
        prepare: (h) => h.api.fails(
          settle,
          422,
          'validation_failed',
          details: {
            'fields': {
              'amount.amount': ['رسالة المبلغ'],
              'account_id': ['رسالة الحساب'],
              'occurred_on': ['رسالة اليوم'],
              'description': ['رسالة الوصف'],
            },
          },
        ),
      );
      await save(tester);
      for (final message in ['رسالة المبلغ', 'رسالة الحساب', 'رسالة اليوم', 'رسالة الوصف', t('error.validation')]) {
        await scrollTo(tester, find.text(message));
      }
    });
  });

  group('a lost answer', () {
    testWidgets('may have saved it: the same again pays once, also when what is left has changed', (tester) async {
      final h = await openForm(tester);
      h.api.on(settle, (request) {
        h.pay(request);
        throw http.ClientException('lost');
      });
      final asked = h.api.sent(one).length;
      await enter(tester, amount(), '3000');
      await save(tester);
      expect(find.text(t('dues.pay.unsure.lost')), findsOneWidget);
      expect(h.api.sent(one).length, greaterThan(asked));
      // The payments tell whether it was saved.
      await tapText(tester, t('dues.pay.unsure.look'));
      await scrollTo(tester, byKey('payment-p1'));
      await goBack(tester);
      h.api.on(settle, h.pay);
      await save(tester);
      expect(h.keysOf(settle).toSet(), hasLength(1));
      expect(h.payments, 1);
      expect(byKey('payment-save'), findsNothing);
    });

    testWidgets('the same when nothing was typed and all of it was paid', (tester) async {
      final h = await openForm(tester);
      h.api.on(settle, (request) {
        h.pay(request);
        throw http.ClientException('lost');
      });
      await save(tester);
      h.api.on(settle, h.pay);
      await save(tester);
      final sent = h.api.sent(settle);
      expect(sent.last.body, sent.first.body);
      expect(h.payments, 1);
    });

    testWidgets('an answer nobody can read is one, and it can be sent as new on purpose', (tester) async {
      final h = await openForm(tester, prepare: (h) => h.api.json(settle, {'data': <String, dynamic>{}}, status: 201));
      await save(tester);
      expect(find.text(t('dues.pay.unsure.stuck')), findsOneWidget);
      h.api.on(settle, h.pay);
      await tapKey(tester, 'unsure-again');
      expect(h.keysOf(settle).toSet(), hasLength(2));
      expect(byKey('payment-save'), findsNothing);
    });

    testWidgets('the first try is still being saved', (tester) async {
      await openForm(tester, prepare: (h) => h.api.fails(settle, 409, 'idempotency_in_progress'));
      await save(tester);
      expect(find.text(t('dues.pay.unsure.running')), findsOneWidget);
    });

    testWidgets('who does not see transactions can look at the payments too', (tester) async {
      final h = DuesHarness(permissions: [...rights.where((right) => right != 'transactions.view')]);
      h.api.on(settle, (_) => throw http.ClientException('lost'));
      await h.start(tester, (context) => openDue(context, 'd1'));
      await tapKey(tester, 'due-settle');
      await save(tester);
      expect(byKey('unsure-look'), findsOneWidget);
    });

    testWidgets('after the form was left it is still said', (tester) async {
      final answer = Completer<http.Response>();
      await openForm(tester, prepare: (h) => h.api.on(settle, (_) => answer.future));
      await tester.tap(byKey('payment-save'));
      await tester.pump();
      await tester.tap(find.byType(BackButton).hitTestable());
      await tester.pump(const Duration(seconds: 1));
      await tester.tap(find.text(t('leave.go')).last);
      await tester.pump(const Duration(seconds: 1));
      answer.complete(FakeApi.error(502, 'server_error', 'x'));
      await tester.pumpAndSettle();
      expect(find.text(t('dues.error.maybe_paid')), findsOneWidget);
    });
  });

  testWidgets('leaving asks before what was typed is gone, and not when nothing was', (tester) async {
    await openForm(tester);
    await goBack(tester);
    expect(byKey('payment-save'), findsNothing);
    await tapKey(tester, 'due-settle');
    await enter(tester, amount(), '10');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
  });

  testWidgets('another workspace closes everything, nothing is asked there and a late answer is not said', (
    tester,
  ) async {
    final answer = Completer<http.Response>();
    final h = await openForm(tester, prepare: (h) => h.api.on(settle, (_) => answer.future));
    await tester.tap(byKey('payment-save'));
    await tester.pump();
    final asked = h.api.sent(one).length;
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('payment-save'), findsNothing);
    answer.complete(
      FakeApi.jsonResponse({
        'data': dueJson('d1', settled: 500000, status: 'settled', payments: [paymentJson('p1')]),
        'meta': {'payment_id': 'p1'},
      }, 201),
    );
    await tester.pumpAndSettle();
    expect(find.textContaining(t('dues.pay.done')), findsNothing);
    expect(h.api.sent(one).length, asked);
  });

  group('linking one that is recorded already', () {
    const mona = {'id': 'mona', 'name': 'منى السيد'};
    const nour = {'id': 'nour', 'name': 'شركة النور'};
    List<Map<String, dynamic>> incomes() => [
      entryJson('i1', type: 'income', amount: 100000, description: 'دفعة أولى', contact: mona, day: '2026-12-20'),
      entryJson('i2', type: 'income', amount: 200000, description: 'تحويل', day: '2026-12-21'),
      entryJson('i3', type: 'income', amount: 300000, description: 'من النور', contact: nour),
      entryJson('i4', type: 'expense', amount: 400000, description: 'مصروف'),
      entryJson(
        'i5',
        type: 'income',
        amount: 10000,
        currency: 'USD',
        worth: 500000,
        description: 'دولارات',
        account: dollars,
      ),
    ];

    Future<DuesHarness> openPicker(
      WidgetTester tester, {
      Map<String, dynamic>? due,
      void Function(DuesHarness h)? prepare,
    }) async {
      final h = await openForm(
        tester,
        due: due,
        prepare: (h) {
          h.entries = incomes();
          prepare?.call(h);
        },
      );
      await tapKey(tester, 'payment-link');
      return h;
    }

    testWidgets('offers what goes the same way, with this contact or none, newest first', (tester) async {
      final h = await openPicker(tester);
      expect(h.api.sent('GET /transactions').last.url.queryParameters['filter[type]'], 'income');
      for (final id in ['link-i1', 'link-i2', 'link-i5']) {
        await scrollTo(tester, byKey(id));
      }
      expect(byKey('link-i3'), findsNothing);
      expect(byKey('link-i4'), findsNothing);
      expect(tester.getTopLeft(byKey('link-i2')).dy, lessThan(tester.getTopLeft(byKey('link-i1')).dy));
    });

    testWidgets('one that pays this due already is not offered again', (tester) async {
      await openPicker(
        tester,
        due: dueJson(
          'd1',
          settled: 100000,
          status: 'partial',
          settle: true,
          payments: [paymentJson('p1', transaction: 'i1')],
        ),
      );
      await scrollTo(tester, byKey('link-i2'));
      expect(byKey('link-i1'), findsNothing);
    });

    testWidgets('an amount owed by you takes an expense', (tester) async {
      await openPicker(
        tester,
        due: dueJson('d1', direction: 'payable', settle: true, payments: const []),
      );
      expect(byKey('link-i4'), findsOneWidget);
      expect(byKey('link-i2'), findsNothing);
    });

    testWidgets('is not offered to who cannot see transactions', (tester) async {
      final h = DuesHarness(permissions: [...rights.where((right) => right != 'transactions.view')]);
      await h.start(tester, (context) => openDue(context, 'd1'));
      await tapKey(tester, 'due-settle');
      expect(byKey('payment-link'), findsNothing);
    });

    testWidgets('without an amount it takes what fits, says how much, and closes everything', (tester) async {
      final h = await openPicker(tester);
      h.api.json(settle, {
        'data': dueJson(
          'd1',
          settled: 200000,
          status: 'partial',
          settle: true,
          payments: [paymentJson('p1', amount: 200000, transaction: 'i2')],
        ),
        'meta': {'payment_id': 'p1'},
      }, status: 201);
      await tapKey(tester, 'link-i2');
      expect(find.text(t('dues.link.all')), findsOneWidget);
      await tapKey(tester, 'link-save');
      expect(h.api.lastBody(settle), {'transaction_id': 'i2'});
      expect(said('أُخذ منها 2,000 ج.م. ما زال 3,000 ج.م مستحقًا.'), findsOneWidget);
      expect(byKey('link-search'), findsNothing);
      expect(byKey('payment-save'), findsNothing);
      expect(byKey('due-settle'), findsOneWidget);
    });

    testWidgets('a part of it: an amount nobody can read is never sent as all of it', (tester) async {
      final h = await openPicker(tester);
      await tapKey(tester, 'link-i2');
      await tapKey(tester, 'link-part');
      await tapKey(tester, 'link-save');
      expect(find.text(t('validation.required')), findsOneWidget);
      await fill(tester, 'link-amount', '2000.01');
      await tapKey(tester, 'link-save');
      expect(find.text(text('dues.error.over_used_left', '2,000')), findsOneWidget);
      expect(h.api.sent(settle), isEmpty);
      await fill(tester, 'link-amount', '500');
      expect(find.text(text('dues.stays.after', '4,500')), findsOneWidget);
      await tapKey(tester, 'link-save');
      expect(h.api.lastBody(settle), {'transaction_id': 'i2', 'amount': money(50000)});
    });

    testWidgets('a transaction that waits pays nothing yet, and says so before and after', (tester) async {
      await openPicker(
        tester,
        prepare: (h) => h.entries = [entryJson('w1', type: 'income', amount: 200000, status: 'pending')],
      );
      await tapKey(tester, 'link-w1');
      await tapKey(tester, 'link-part');
      await fill(tester, 'link-amount', '500');
      expect(said('يبقى 5,000 ج.م مستحقًا بعدها. منه 500 ج.م في الانتظار.'), findsOneWidget);
    });

    testWidgets('the message after linking one that waits says the same', (tester) async {
      final h = await openPicker(
        tester,
        prepare: (h) => h.entries = [entryJson('w1', type: 'income', amount: 50000, status: 'pending')],
      );
      h.api.json(settle, {
        'data': dueJson(
          'd1',
          waiting: 50000,
          settle: true,
          payments: [paymentJson('p1', amount: 50000, status: 'pending', transaction: 'w1')],
        ),
        'meta': {'payment_id': 'p1'},
      }, status: 201);
      await tapKey(tester, 'link-w1');
      await tapKey(tester, 'link-save');
      expect(said('أُخذ منها 500 ج.م. ما زال 5,000 ج.م مستحقًا. منه 500 ج.م في الانتظار.'), findsOneWidget);
    });

    testWidgets('one in another currency needs the amount', (tester) async {
      final h = await openPicker(tester);
      await tapKey(tester, 'link-i5');
      expect(find.text(t('dues.link.amount_other')), findsOneWidget);
      expect(byKey('link-part'), findsNothing);
      await tapKey(tester, 'link-save');
      expect(h.api.sent(settle), isEmpty);
      await fill(tester, 'link-amount', '4800');
      await tapKey(tester, 'link-save');
      expect(h.api.lastBody(settle), {'transaction_id': 'i5', 'amount': money(480000)});
    });

    for (final (code, details, message) in [
      ('transaction_already_linked', <String, Object?>{}, t('dues.error.already_linked')),
      ('transaction_over_used', {'remaining': money(0)}, t('dues.error.used_up')),
      (
        'transaction_over_used',
        {'remaining': money(3000)},
        t('dues.error.over_used_left', params: {'amount': '\u206630\u2069 ج.م'}),
      ),
      ('due_over_settled', {'remaining': money(0)}, t('dues.pay.nothing_left')),
      (
        'validation_failed',
        {
          'fields': {
            'transaction_id': ['رسالة المعاملة'],
          },
        },
        'رسالة المعاملة',
      ),
    ]) {
      testWidgets('refused with $code: $message', (tester) async {
        await openPicker(
          tester,
          prepare: (h) => h.api.fails(settle, code == 'validation_failed' ? 422 : 409, code, details: details),
        );
        await tapKey(tester, 'link-i2');
        await tapKey(tester, 'link-save');
        await scrollTo(tester, find.text(message));
        expect(find.text(t('error.validation')), findsOneWidget);
      });
    }

    testWidgets('a lost answer: the same again pays once', (tester) async {
      final h = await openPicker(tester);
      h.api.on(settle, (request) {
        h.pay(request);
        throw http.ClientException('lost');
      });
      await tapKey(tester, 'link-i2');
      await tapKey(tester, 'link-save');
      expect(find.text(t('dues.pay.unsure.lost')), findsOneWidget);
      await tapText(tester, t('dues.pay.unsure.look'));
      await scrollTo(tester, byKey('payment-p1'));
      await goBack(tester);
      h.api.on(settle, h.pay);
      await tapKey(tester, 'link-save');
      expect(h.keysOf(settle).toSet(), hasLength(1));
      expect(h.payments, 1);
      expect(byKey('link-save'), findsNothing);
    });

    testWidgets('a search asks the API, and what is called exactly so stands first', (tester) async {
      final h = await openPicker(
        tester,
        prepare: (h) => h.entries = [
          entryJson('a', type: 'income', description: 'تحويل بنكي', day: '2026-12-21'),
          entryJson('b', type: 'income', description: 'تحويل', day: '2026-12-01'),
        ],
      );
      await type(tester, 'link-search', 'تحويل');
      await tester.pump(const Duration(milliseconds: 400));
      await tester.pumpAndSettle();
      expect(h.api.sent('GET /transactions').last.url.queryParameters['filter[search]'], 'تحويل');
      expect(tester.getTopLeft(byKey('link-b')).dy, lessThan(tester.getTopLeft(byKey('link-a')).dy));
      await type(tester, 'link-search', 'لا شيء');
      await tester.pump(const Duration(milliseconds: 400));
      await tester.pumpAndSettle();
      expect(find.text(t('common.no_match')), findsOneWidget);
    });

    testWidgets('pages without anything that fits are passed over by themselves', (tester) async {
      final h = await openPicker(
        tester,
        prepare: (h) => h
          ..pageSize = 2
          ..entries = [
            for (var i = 0; i < 6; i++) entryJson('n$i', type: 'income', contact: nour),
            entryJson('mine', type: 'income', contact: mona, day: '2026-12-01'),
          ],
      );
      await scrollTo(tester, byKey('link-mine'));
      expect(byKey('link-more'), findsNothing);
      expect(h.api.sent('GET /transactions').where((r) => r.url.queryParameters['cursor'] != null), hasLength(3));
    });

    testWidgets('but not for ever: then the person is asked', (tester) async {
      await openPicker(
        tester,
        prepare: (h) => h
          ..pageSize = 1
          ..entries = [
            for (var i = 0; i < 9; i++) entryJson('n$i', type: 'income', contact: nour),
            entryJson('mine', type: 'income', contact: mona, day: '2026-12-01'),
          ],
      );
      expect(byKey('link-mine'), findsNothing);
      expect(byKey('link-more'), findsOneWidget);
      for (var i = 0; i < 4; i++) {
        await tapKey(tester, 'link-more');
      }
      expect(byKey('link-mine'), findsOneWidget);
    });

    testWidgets('nothing that fits, and a list that does not load', (tester) async {
      final h = await openPicker(tester, prepare: (h) => h.entries = []);
      expect(find.text(t('dues.link.empty')), findsOneWidget);
      await goBack(tester);
      h.api.fails('GET /transactions', 500, 'server_error');
      await tapKey(tester, 'payment-link');
      expect(find.text(t('common.try_again')), findsOneWidget);
    });

    testWidgets('one from a private account says what the others see', (tester) async {
      await openPicker(tester, prepare: (h) => h.entries = [entryJson('i9', type: 'income', private: true)]);
      await tapKey(tester, 'link-i9');
      await scrollTo(tester, byKey('payment-private'));
    });

    testWidgets('and nothing of others to who is alone', (tester) async {
      await openPicker(
        tester,
        prepare: (h) => h
          ..alone = true
          ..entries = [entryJson('i9', type: 'income', private: true)],
      );
      await tapKey(tester, 'link-i9');
      // It would stand at the end.
      await scrollTo(tester, byKey('link-part'));
      await tester.drag(find.byType(ListView).hitTestable().last, const Offset(0, -600));
      await tester.pumpAndSettle();
      expect(byKey('payment-private'), findsNothing);
    });
  });

  testWidgets('the transaction says what holds it, in the words of the API', (tester) async {
    for (final (module, message) in [
      ('contacts', 'هذه المعاملة تسدّد مبلغًا مستحقًا.'),
      ('accounts', 'هذه المعاملة تصحّح رصيدًا.'),
    ]) {
      final h = DuesHarness();
      h.change('e2', {
        'in_use_by': {'module': module, 'message': message},
      });
      await h.start(tester, (context) => openTransaction(context, 'e2'));
      expect(inside('entry-held', message), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    }
  });
}
