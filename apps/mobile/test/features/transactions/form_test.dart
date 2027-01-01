import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/transactions/presentation/entry_form_screen.dart' show changeTransaction;
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  const create = 'POST /transactions';
  const move = 'POST /transactions/transfer';

  Future<void> save(WidgetTester tester) => tapKey(tester, 'entry-save');

  Future<EntriesHarness> open(
    WidgetTester tester, {
    TransactionType type = TransactionType.expense,
    String language = 'ar',
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = EntriesHarness(language: language);
    prepare?.call(h);
    await h.start(tester, (context) => addTransaction(context, type: type));
    return h;
  }

  /// Opens the form to change the transaction [id].
  Future<EntriesHarness> openToChange(
    WidgetTester tester,
    String id, {
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = EntriesHarness();
    prepare?.call(h);
    await h.start(tester, (context) => changeTransaction(context, Transaction.fromJson(h.entryOf(id)!)));
    return h;
  }

  Future<void> pickAccount(WidgetTester tester, String key, String name) async {
    await tapKey(tester, key);
    await tapText(tester, name);
  }

  /// Picks a day of this month.
  Future<void> pickDay(WidgetTester tester, int day) async {
    await tapKey(tester, 'entry-day');
    await tapVisible(tester, find.text('$day').first);
    await tapText(tester, MaterialLocalizations.of(tester.element(find.byType(DatePickerDialog))).okButtonLabel);
  }

  group('an expense', () {
    for (final language in ['ar', 'en']) {
      testWidgets('takes an amount and one tap; the account is chosen already ($language)', (tester) async {
        final h = await open(tester, language: language);
        expect(inside('entry-account', 'نقدية البيت'), findsOneWidget);
        await fill(tester, 'entry-amount', '120.5');
        await save(tester);
        expect(h.api.lastBody(create), {
          'type': 'expense',
          'account_id': 'cash',
          'amount': money(12050),
          'status': 'posted',
        });
        expect(h.keysOf(create).single, isNotEmpty);
        expect(byKey('entry-save'), findsNothing);
        expect(find.text(t('transactions.added', language: language)), findsOneWidget);
        expect(tester.takeException(), isNull);
      });
    }

    testWidgets('the account that was used last is chosen the next time, for this workspace only', (tester) async {
      final h = await open(tester);
      await pickAccount(tester, 'entry-account', 'حساب الراتب');
      await fill(tester, 'entry-amount', '1');
      await save(tester);
      // The message covers the buttons for a while.
      await waitForMessage(tester);
      await tapKey(tester, 'quick-action-transaction.income');
      expect(inside('entry-account', 'حساب الراتب'), findsOneWidget);
      await goBack(tester);
      h.places = [accountJson('till', 'درج المحل', type: 'cash'), accountJson('salary', 'حساب الراتب')];
      h.api.json('GET /accounts', {
        'data': h.places,
        'meta': {'next_cursor': null},
      });
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      await tapKey(tester, 'quick-action-transaction.income');
      expect(inside('entry-account', 'درج المحل'), findsOneWidget);
    });

    testWidgets('the first account is one that counts in what can be spent', (tester) async {
      await open(
        tester,
        prepare: (h) => h.places = [
          accountJson('box', 'صندوق الطوارئ', type: 'cash', spend: false),
          accountJson('salary', 'حساب الراتب'),
        ],
      );
      expect(inside('entry-account', 'حساب الراتب'), findsOneWidget);
    });

    testWidgets('a day that was picked is sent, also when it is today on the phone', (tester) async {
      final h = await open(tester);
      await fill(tester, 'entry-amount', '5');
      await pickDay(tester, 22);
      await save(tester);
      expect(h.api.lastBody(create), containsPair('occurred_on', today));
    });

    testWidgets('sends everything that was chosen', (tester) async {
      final h = await open(tester);
      await fill(tester, 'entry-amount', '75');
      await tapKey(tester, 'entry-category');
      await tapText(tester, 'البيت');
      await pickDay(tester, 20);
      await fill(tester, 'entry-description', 'لمبات');
      await tapKey(tester, 'entry-more');
      await tapKey(tester, 'entry-contact');
      await tapText(tester, 'منى السيد');
      await tapKey(tester, 'entry-tags');
      await tapText(tester, 'الساحل');
      await tapKey(tester, 'tag-picker-done');
      await tapKey(tester, 'status-draft');
      await save(tester);
      expect(h.api.lastBody(create), {
        'type': 'expense',
        'account_id': 'cash',
        'amount': money(7500),
        'occurred_on': '2026-12-20',
        'description': 'لمبات',
        'contact_id': 'mona',
        'lines': [
          {'category_id': 'home'},
        ],
        'tag_ids': ['t2'],
        'status': 'draft',
      });
      expect(find.text(t('transactions.added_draft')), findsOneWidget);
    });

    testWidgets('without an amount nothing is sent', (tester) async {
      final h = await open(tester);
      await save(tester);
      expect(find.text(t('validation.required')), findsOneWidget);
      await fill(tester, 'entry-amount', '0');
      await save(tester);
      expect(find.text(t('transactions.error.amount')), findsOneWidget);
      expect(h.api.sent(create), isEmpty);
    });

    testWidgets('without an account it leads to one', (tester) async {
      await open(tester, prepare: (h) => h.places = []);
      expect(inside('entry-account', t('transactions.first_account')), findsOneWidget);
      await fill(tester, 'entry-amount', '5');
      await save(tester);
      expect(inside('entry-account', t('transactions.pick_account')), findsWidgets);
    });

    testWidgets('a private account says before saving that only you see it', (tester) async {
      await open(tester);
      expect(find.text(t('accounts.private')), findsNothing);
      await pickAccount(tester, 'entry-account', 'محفظة الهاتف');
      await scrollTo(tester, byKey('entry-account'));
      expect(find.text(t('accounts.private')), findsOneWidget);
    });

    testWidgets('what waits for approval is no error', (tester) async {
      await open(tester, prepare: (h) => h.api.json(create, {'data': entryJson('w1', status: 'pending')}, status: 201));
      await fill(tester, 'entry-amount', '5');
      await save(tester);
      expect(find.text(t('transactions.needs_approval')), findsOneWidget);
    });

    testWidgets('the messages of the API stand at their fields', (tester) async {
      await open(
        tester,
        prepare: (h) => h.api.fails(
          create,
          422,
          'validation_failed',
          details: {
            'fields': {
              'amount.amount': ['رسالة المبلغ'],
              'occurred_on': ['رسالة اليوم'],
              'tag_ids.0': ['رسالة الوسم'],
            },
          },
        ),
      );
      await fill(tester, 'entry-amount', '5');
      await save(tester);
      for (final message in ['رسالة المبلغ', 'رسالة اليوم', 'رسالة الوسم', t('error.validation')]) {
        await scrollTo(tester, find.text(message));
      }
    });
  });

  group('a day that has not come', () {
    testWidgets('is kept as waiting, and says so before it is saved', (tester) async {
      final h = await open(tester);
      await fill(tester, 'entry-amount', '45');
      expect(byKey('entry-ahead'), findsNothing);
      await pickDay(tester, 25);
      expect(inside('entry-ahead', t('transactions.ahead_waiting')), findsOneWidget);
      await tapKey(tester, 'entry-more');
      expect(byKey('status-recorded'), findsNothing);
      await save(tester);
      expect(h.api.lastBody(create), containsPair('status', 'pending'));
      expect(h.api.lastBody(create), containsPair('occurred_on', '2026-12-25'));
      expect(find.text(t('transactions.added_waiting')), findsOneWidget);
    });

    testWidgets('is refused for one that is recorded', (tester) async {
      final h = await openToChange(tester, 'e1');
      await pickDay(tester, 25);
      await save(tester);
      expect(inside('entry-day', t('transactions.day_not_come')), findsOneWidget);
      expect(h.api.sent('PATCH /transactions/e1'), isEmpty);
    });
  });

  group('a split', () {
    testWidgets('shows what is left all the time and saves only when nothing is', (tester) async {
      final h = await open(tester);
      await fill(tester, 'entry-amount', '100');
      await tapKey(tester, 'entry-more');
      await tapKey(tester, 'entry-split');
      expect(find.text(t('transactions.split.left')), findsOneWidget);
      await fill(tester, 'part-amount-0', '70');
      expect(inside('entry-left', '30'), findsOneWidget);
      await save(tester);
      expect(h.api.sent(create), isEmpty);
      expect(find.text(t('transactions.split.every_amount')), findsOneWidget);
      await fill(tester, 'part-amount-1', '40');
      expect(find.text(t('transactions.split.too_much')), findsOneWidget);
      expect(inside('entry-left', '10'), findsOneWidget);
      await save(tester);
      expect(h.api.sent(create), isEmpty);
      expect(find.text(t('transactions.split.not_even')), findsOneWidget);
      await fill(tester, 'part-amount-1', '');
      await tapKey(tester, 'part-rest-1');
      expect(inside('entry-left', '0'), findsOneWidget);
      await tapKey(tester, 'part-category-0');
      await tapText(tester, 'البيت');
      await fill(tester, 'part-note-1', 'هدية');
      await save(tester);
      expect(h.api.lastBody(create)['lines'], [
        {'category_id': 'home', 'amount': money(7000)},
        {'category_id': null, 'amount': money(3000), 'note': 'هدية'},
      ]);
    });

    testWidgets('with one part left it is one amount again', (tester) async {
      final h = await open(tester);
      await fill(tester, 'entry-amount', '100');
      await tapKey(tester, 'entry-more');
      await tapKey(tester, 'entry-split');
      await tapKey(tester, 'part-remove-1');
      expect(byKey('entry-left'), findsNothing);
      await save(tester);
      expect(h.api.lastBody(create), isNot(contains('lines')));
    });
  });

  group('a transfer', () {
    testWidgets('goes between two accounts, never to the same one', (tester) async {
      final h = await open(tester, type: TransactionType.transfer);
      await tapKey(tester, 'entry-to');
      expect(byKey('pick-salary'), findsOneWidget);
      expect(byKey('pick-cash'), findsNothing);
      await tapText(tester, 'حساب الراتب');
      await fill(tester, 'entry-amount', '1000');
      expect(byKey('entry-received'), findsNothing);
      expect(byKey('entry-category'), findsNothing);
      await save(tester);
      expect(h.api.lastBody(move), {
        'from_account_id': 'cash',
        'to_account_id': 'salary',
        'amount': money(100000),
        'status': 'posted',
      });
    });

    testWidgets('after another type it never goes to the account it comes from', (tester) async {
      final h = await open(tester, type: TransactionType.transfer);
      await pickAccount(tester, 'entry-to', 'حساب الراتب');
      await fill(tester, 'entry-amount', '1000');
      await tapKey(tester, 'type-expense');
      await pickAccount(tester, 'entry-account', 'حساب الراتب');
      await tapKey(tester, 'type-transfer');
      expect(inside('entry-account', 'حساب الراتب'), findsOneWidget);
      expect(inside('entry-to', t('transactions.pick_account')), findsOneWidget);
      await save(tester);
      expect(h.api.sent(move), isEmpty);
    });

    testWidgets('between a private and a shared account says that the others see one side', (tester) async {
      await open(
        tester,
        type: TransactionType.transfer,
        prepare: (h) => h.places = [
          accountJson('cash', 'نقدية البيت', type: 'cash'),
          accountJson('salary', 'حساب الراتب'),
          accountJson('wallet', 'محفظة الهاتف', type: 'wallet', private: true),
          accountJson('safe', 'خزنة', type: 'cash', private: true),
        ],
      );
      await pickAccount(tester, 'entry-to', 'محفظة الهاتف');
      expect(inside('entry-half-private', t('transactions.private_side')), findsOneWidget);
      expect(find.text(t('accounts.private')), findsNothing);
      await pickAccount(tester, 'entry-account', 'خزنة');
      expect(byKey('entry-half-private'), findsNothing);
      expect(find.text(t('accounts.private')), findsNWidgets(2));
    });

    testWidgets('between two currencies asks for both amounts and says what one unit cost', (tester) async {
      final h = await open(tester, type: TransactionType.transfer);
      await pickAccount(tester, 'entry-to', 'توفير بالدولار');
      await fill(tester, 'entry-amount', '5423');
      await save(tester);
      expect(h.api.sent(move), isEmpty);
      await fill(tester, 'entry-received', '100');
      expect(inside('unit-price', '54.23'), findsOneWidget);
      expect(byKey('entry-rate-now'), findsNothing);
      await save(tester);
      expect(h.api.lastBody(move)['amount'], money(542300));
      expect(h.api.lastBody(move)['received'], money(10000, 'USD'));
    });
  });

  group('another currency', () {
    testWidgets('uses the rate of the day without a word, and one that is typed as it was typed', (tester) async {
      final h = await open(tester);
      await pickAccount(tester, 'entry-account', 'توفير بالدولار');
      await fill(tester, 'entry-amount', '10');
      await scrollTo(tester, byKey('entry-rate-now'));
      expect(inside('entry-rate-now', '54.23'), findsOneWidget);
      await tapKey(tester, 'entry-rate-type');
      await save(tester);
      expect(h.api.sent(create), isEmpty);
      await fill(tester, 'entry-rate', '55.10');
      await save(tester);
      expect(h.api.lastBody(create)['fx_typed'], {'rate': '55.1', 'per': 'USD'});
    });

    testWidgets('a rate nobody finished does not stand in the way after its field is gone', (tester) async {
      final h = await open(tester);
      await pickAccount(tester, 'entry-account', 'توفير بالدولار');
      await fill(tester, 'entry-amount', '10');
      await tapKey(tester, 'entry-rate-type');
      // The field is still there: so is what is missing in it.
      await tapKey(tester, 'type-income');
      await save(tester);
      expect(h.api.sent(create), isEmpty);
      await tapKey(tester, 'type-transfer');
      await tapKey(tester, 'type-expense');
      expect(inside('entry-rate-now', '54.23'), findsOneWidget);
      await save(tester);
      expect(h.api.lastBody(create), isNot(contains('fx_typed')));
      expect(h.made, 1);
    });

    testWidgets('a rate can be typed the other way round, or taken back', (tester) async {
      final h = await open(tester);
      await pickAccount(tester, 'entry-account', 'توفير بالدولار');
      await fill(tester, 'entry-amount', '10');
      await tapKey(tester, 'entry-rate-type');
      await tapKey(tester, 'entry-rate-turn');
      await fill(tester, 'entry-rate', '0.018');
      h.api.offline = true;
      await save(tester);
      h.api.offline = false;
      expect(h.api.lastBody(create)['fx_typed'], {'rate': '0.018', 'per': 'EGP'});
      await tapKey(tester, 'entry-rate-day');
      await save(tester);
      expect(h.api.lastBody(create), isNot(contains('fx_typed')));
      // Another content is another request.
      expect(h.keysOf(create).toSet(), hasLength(2));
    });

    testWidgets('without a rate for the day it asks for one', (tester) async {
      final h = await open(
        tester,
        prepare: (h) => h.api.fails(create, 422, 'exchange_rate_missing', details: {'on': today, 'currency': 'USD'}),
      );
      await pickAccount(tester, 'entry-account', 'توفير بالدولار');
      await fill(tester, 'entry-amount', '10');
      await save(tester);
      await scrollTo(tester, find.text(t('transactions.rate_needed')));
      expect(h.made, 0);
    });
  });

  group('a lost answer', () {
    testWidgets('may have recorded it: trying again without a change never does it twice', (tester) async {
      final h = await open(tester);
      h.api.on(create, (request) {
        h.record(request);
        throw http.ClientException('lost');
      });
      await fill(tester, 'entry-amount', '20');
      await save(tester);
      expect(find.text(t('transactions.error.maybe_added')), findsOneWidget);
      h.takes();
      await save(tester);
      expect(h.keysOf(create).toSet(), hasLength(1));
      expect(h.made, 1);
      expect(byKey('entry-save'), findsNothing);
    });

    testWidgets('after an error of the service it leads to the list', (tester) async {
      final h = await open(tester, prepare: (h) => h.api.fails(create, 500, 'server_error'));
      final asked = h.api.sent('GET /transactions').length;
      await fill(tester, 'entry-amount', '20');
      await save(tester);
      expect(find.text(t('transactions.error.maybe_added_new')), findsOneWidget);
      // The balances and the lists are asked for again.
      expect(h.api.sent('GET /accounts').length, greaterThan(1));
      await goBack(tester);
      await tapText(tester, t('leave.unsaved'));
      expect(h.api.sent('GET /transactions').length, greaterThan(asked));
    });

    testWidgets('after an error of the service it can be recorded as a new one, on purpose', (tester) async {
      final h = await open(tester, prepare: (h) => h.api.fails(create, 500, 'server_error'));
      await fill(tester, 'entry-amount', '20');
      await save(tester);
      // The API answers the same key with the same error.
      await save(tester);
      expect(h.keysOf(create).toSet(), hasLength(1));
      await tapKey(tester, 'unsure-look');
      expect(byKey('transactions-search'), findsOneWidget);
      await goBack(tester);
      h.takes();
      await tapKey(tester, 'unsure-again');
      expect(h.keysOf(create).toSet(), hasLength(2));
      expect(h.api.lastBody(create), containsPair('amount', money(2000)));
      expect(h.made, 1);
      expect(byKey('entry-save'), findsNothing);
    });

    testWidgets('after 502 and 504 the first try may still be running: only the same again', (tester) async {
      for (final status in [502, 504]) {
        final h = await open(tester, prepare: (h) => h.api.fails(create, status, 'server_error'));
        await fill(tester, 'entry-amount', '20');
        await save(tester);
        expect(find.text(t('transactions.error.maybe_added')), findsOneWidget);
        expect(byKey('unsure-again'), findsNothing);
        await save(tester);
        expect(h.keysOf(create).toSet(), hasLength(1));
        await tester.pumpWidget(const SizedBox());
      }
    });

    testWidgets('a first try that never ends can be let go after a while', (tester) async {
      final h = await open(tester, prepare: (h) => h.api.fails(create, 409, 'idempotency_in_progress'));
      await fill(tester, 'entry-amount', '20');
      await save(tester);
      expect(find.text(t('transactions.error.in_progress')), findsOneWidget);
      expect(byKey('unsure-again'), findsNothing);
      h.now = h.now.add(const Duration(minutes: 3));
      await save(tester);
      expect(byKey('unsure-again'), findsOneWidget);
    });

    testWidgets('a change, a refusal and a change back send the first request again', (tester) async {
      final h = await open(tester);
      h.api.on(create, (request) {
        h.record(request);
        throw http.ClientException('lost');
      });
      await fill(tester, 'entry-amount', '20');
      await save(tester);
      h.api.fails(
        create,
        422,
        'validation_failed',
        details: {
          'fields': {
            'amount': ['رسالة المبلغ'],
          },
        },
      );
      await fill(tester, 'entry-amount', '30');
      await save(tester);
      expect(find.text('رسالة المبلغ'), findsOneWidget);
      // The first may still be there.
      expect(find.text(t('transactions.error.maybe_added')), findsOneWidget);
      h.takes();
      await fill(tester, 'entry-amount', '20');
      await save(tester);
      final keys = h.keysOf(create);
      expect(keys[1], isNot(keys[0]));
      expect(keys[2], keys[0]);
      expect(h.made, 1);
    });

    testWidgets('an answer nobody can read is a lost one', (tester) async {
      await open(tester, prepare: (h) => h.api.json(create, {'data': <String, dynamic>{}}, status: 201));
      await fill(tester, 'entry-amount', '20');
      await save(tester);
      expect(find.text(t('transactions.error.maybe_added_new')), findsOneWidget);
    });
  });

  group('leaving', () {
    testWidgets('asks before what was typed is gone, and not when nothing was', (tester) async {
      await open(tester);
      await goBack(tester);
      expect(byKey('entry-save'), findsNothing);
      await tapKey(tester, 'quick-action-transaction.expense');
      await fill(tester, 'entry-amount', '20');
      await goBack(tester);
      expect(find.text(t('leave.title')), findsOneWidget);
      await tapText(tester, t('leave.stay'));
      expect(byKey('entry-save'), findsOneWidget);
    });

    testWidgets('while it is saved: the answer is still said', (tester) async {
      final h = await open(tester);
      final answer = Completer<http.Response>();
      h.api.on(create, (_) => answer.future);
      await fill(tester, 'entry-amount', '20');
      await tester.tap(byKey('entry-save'));
      await tester.pump();
      await tester.tap(find.byType(BackButton).hitTestable());
      await tester.pump(const Duration(seconds: 1));
      await tester.tap(find.text(t('leave.go')).last);
      await tester.pump(const Duration(seconds: 1));
      answer.complete(FakeApi.jsonResponse({'data': entryJson('x1')}, 201));
      await tester.pumpAndSettle();
      expect(find.text(t('transactions.added')), findsOneWidget);
    });

    testWidgets('another workspace closes it, and nothing typed is sent there', (tester) async {
      final h = await open(tester);
      await fill(tester, 'entry-amount', '20');
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('entry-save'), findsNothing);
      expect(h.api.sent(create), isEmpty);
    });
  });

  group('changing', () {
    testWidgets('sends only what is different', (tester) async {
      final h = await openToChange(tester, 'e1');
      await fill(tester, 'entry-description', 'عشاء');
      await save(tester);
      expect(h.api.lastBody('PATCH /transactions/e1'), {'description': 'عشاء'});
    });

    testWidgets('nothing different sends nothing', (tester) async {
      final h = await openToChange(tester, 'e1');
      await save(tester);
      expect(h.api.sent('PATCH /transactions/e1'), isEmpty);
      expect(byKey('entry-save'), findsNothing);
    });

    testWidgets('typing in an amount of a thousand or more changes what is on the screen', (tester) async {
      final h = await openToChange(tester, 'e2');
      expect(fieldValue(tester, 'entry-amount').text, '9,000');
      // With the keyboard: everything is selected, and typing takes its place.
      final field = tester.widget<EditableText>(
        find.descendant(of: byKey('entry-amount'), matching: find.byType(EditableText)),
      );
      await scrollTo(tester, byKey('entry-amount'));
      field.controller.selection = const TextSelection(baseOffset: 0, extentOffset: 5);
      field.focusNode.requestFocus();
      await tester.pumpAndSettle();
      final now = fieldValue(tester, 'entry-amount');
      expect((now.text, now.selection.start, now.selection.end), ('9000', 0, 4));
      expect(TextEditingValue.fromJSON(tester.testTextInput.editingState!).selection, now.selection);
      await typeKeys(tester, '٥٠٠٠');
      expect(fieldValue(tester, 'entry-amount').text, '5000');
      field.focusNode.unfocus();
      await tester.pumpAndSettle();

      // With a finger: the caret stands where it was put, and nothing is selected out of sight.
      expect(fieldValue(tester, 'entry-amount').text, '5,000');
      final text = tester.getRect(find.descendant(of: byKey('entry-amount'), matching: find.byType(EditableText)));
      await tester.tapAt(text.centerLeft + const Offset(1, 0));
      await tester.pumpAndSettle();
      final tapped = fieldValue(tester, 'entry-amount');
      expect(tapped.text, '5000');
      expect(tapped.selection.isCollapsed, isTrue);
      final at = tapped.selection.start;
      await typeKeys(tester, '1');
      final typed = '5000'.replaceRange(at, at, '1');
      expect(fieldValue(tester, 'entry-amount').text, typed);
      await save(tester);
      expect(h.api.lastBody('PATCH /transactions/e2'), {'amount': money(int.parse(typed) * 100)});
    });

    testWidgets('hidden balances stay hidden until the person wants to change the amount', (tester) async {
      final h = await openToChange(tester, 'e1', prepare: (h) => h.hideBalances());
      expect(byKey('entry-amount'), findsNothing);
      expect(find.textContaining('120.50', findRichText: true), findsNothing);
      await tapKey(tester, 'entry-amount-hidden');
      await fill(tester, 'entry-amount', '130');
      await save(tester);
      expect(h.api.lastBody('PATCH /transactions/e1'), {'amount': money(13000)});
    });

    testWidgets('a refusal of the API is said in words of the app', (tester) async {
      await openToChange(
        tester,
        'e1',
        prepare: (h) => h.api.fails('PATCH /transactions/e1', 409, 'transaction_needs_approval'),
      );
      await fill(tester, 'entry-description', 'عشاء');
      await save(tester);
      expect(find.text(t('transactions.error.needs_approval')), findsOneWidget);
    });
  });

  testWidgets('files are offered to who may change the transaction afterwards', (tester) async {
    for (final (rights, count) in [
      (allRights, findsOneWidget),
      ([...allRights.where((right) => right != 'transactions.update')], findsNothing),
    ]) {
      final h = EntriesHarness(permissions: rights, source: FakeAttachmentSource());
      await h.start(tester, addTransaction);
      await tapKey(tester, 'entry-more');
      expect(byKey('attachment-add'), count);
      await tester.pumpWidget(const SizedBox());
    }
  });

  testWidgets('files chosen on a new one are added after it is saved, and what failed is said', (tester) async {
    final source = FakeAttachmentSource()..next = [phoneFile('receipt.pdf')];
    final h = EntriesHarness(source: source);
    h.api.fails('POST /attachments', 422, 'file_type_not_allowed', message: 'لا يُقبل هذا النوع.');
    await h.start(tester, addTransaction);
    await fill(tester, 'entry-amount', '20');
    await tapKey(tester, 'entry-more');
    await tapKey(tester, 'attachment-add');
    await tapKey(tester, 'attachment-from-files');
    await save(tester);
    expect(h.api.sent('POST /attachments'), hasLength(1));
    expect(h.made, 1);
    expect(find.textContaining('receipt.pdf'), findsWidgets);
  });

  group('what another record needs', () {
    Map<String, dynamic> by(String module) => {
      'in_use_by': {'module': module, 'message': 'مرتبطة بسجل آخر.'},
    };

    testWidgets('stays as it is, and the rest can be changed', (tester) async {
      final h = await openToChange(tester, 'e1', prepare: (h) => h.change('e1', by('people_ledger')));
      expect(inside('entry-kept', 'مرتبطة بسجل آخر.'), findsOneWidget);
      expect(byKey('type-income'), findsNothing);
      expect(byKey('entry-amount'), findsNothing);
      expect(inside('entry-amount-kept', '120.50'), findsOneWidget);
      await tapKey(tester, 'entry-account');
      expect(find.byType(BottomSheet), findsNothing);
      await fill(tester, 'entry-description', 'سلفة');
      await save(tester);
      expect(h.api.lastBody('PATCH /transactions/e1'), {'description': 'سلفة'});
    });

    testWidgets('of a split the parts stay too', (tester) async {
      final h = await openToChange(
        tester,
        'e1',
        prepare: (h) => h.change('e1', {
          ...by('shared_expenses'),
          'lines': [lineJson('a', 6000, category: food), lineJson('b', 6050)],
        }),
      );
      await scrollTo(tester, byKey('entry-parts-kept'));
      expect(inside('entry-parts-kept', 'الطعام'), findsOneWidget);
      await fill(tester, 'entry-description', 'عشاء');
      await save(tester);
      expect(h.api.lastBody('PATCH /transactions/e1'), {'description': 'عشاء'});
    });

    testWidgets('one nobody here knows: everything is open, and the API says it', (tester) async {
      await openToChange(tester, 'e1', prepare: (h) => h.change('e1', by('brand_new_module')));
      expect(byKey('entry-kept'), findsNothing);
      expect(byKey('entry-amount'), findsOneWidget);
    });
  });
}
