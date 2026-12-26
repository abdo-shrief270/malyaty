import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

Map<String, dynamic> created(Map<String, dynamic> account, [List<String> modules = const []]) => {
  'data': account,
  'meta': {'modules_enabled': modules},
};

Finder field(String name) => find.byKey(Key('account-$name'));

void main() {
  final save = field('save');

  /// Answers the next POST with [account] and lists it from then on.
  void accepts(Harness h, Map<String, dynamic> account, [List<String> modules = const []]) {
    h.api.json('POST /accounts', created(account, modules), status: 201);
    serveAccounts(h.api, [...someAccounts(), account]);
  }

  for (final language in ['ar', 'en']) {
    testWidgets('a card: what is owed is typed as a positive number and sent as a negative one ($language)', (
      tester,
    ) async {
      final h = await openAccounts(tester, language: language);
      await tapVisible(tester, find.byKey(const Key('accounts-add')));
      expect(find.text(t('accounts.type_once', language: language)), findsOneWidget);
      expect(find.byKey(const ValueKey('account-type-custody')), findsNothing, reason: 'not a business');
      await tapVisible(tester, find.byKey(const ValueKey('account-type-credit_card')));

      await tapVisible(tester, save);
      expect(find.text(t('accounts.error.check', language: language)), findsOneWidget);
      expect(find.text(t('validation.required', language: language)), findsOneWidget);
      expect(find.text(t('accounts.error.amount', language: language)), findsNothing, reason: 'nothing typed is 0');
      expect(h.api.sent('POST /accounts'), isEmpty);

      await write(tester, 'account-name', '  بطاقتي ');
      expect(find.text(t('validation.required', language: language)), findsNothing, reason: 'something is in it now');
      expect(find.text(t('accounts.amount.card', language: language)), findsOneWidget);
      expect(field('below-zero'), findsNothing);
      await write(tester, 'account-opening_balance', '1250.5');
      accepts(h, accountJson('new', 'بطاقتي', type: 'credit_card', balance: -125050));
      await tapVisible(tester, save);
      expect(h.api.lastBody('POST /accounts'), {
        'type': 'credit_card',
        'name': 'بطاقتي',
        'currency': 'EGP',
        'opening_balance': moneyJson(-125050),
        'visibility': 'workspace',
        'include_in_safe_to_spend': false,
      });
      expect(find.text(t('accounts.added', language: language, params: {'name': 'بطاقتي'})), findsOneWidget);
      await scrollTo(tester, account('new'));
      expect(inside(account('new'), t('accounts.owed', language: language)), findsOneWidget);
    });
  }

  testWidgets('a bank account below zero, on another day, private, with its bank and last digits', (tester) async {
    final h = await openAccounts(tester);
    await openForm(tester, 'bank');
    await write(tester, 'account-name', 'جاري');
    await write(tester, 'account-opening_balance', '75');
    await tapVisible(tester, field('below-zero'));
    await tapVisible(tester, field('opening_on'));
    await tester.tap(find.text('15'));
    await tester.pumpAndSettle();
    await tester.tap(find.descendant(of: find.byType(DatePickerDialog), matching: find.byType(TextButton)).last);
    await tester.pumpAndSettle();
    await write(tester, 'account-institution', 'بنك مصر');
    await write(tester, 'account-last_four', '٤٣٢١');
    expect(find.text(t('accounts.private_off')), findsOneWidget);
    await tapVisible(tester, field('private'));
    expect(find.text(t('accounts.private_on')), findsOneWidget);
    await tapVisible(tester, field('spend'));
    accepts(h, accountJson('new', 'جاري', balance: -7500, private: true));
    await tapVisible(tester, save);
    expect(h.api.lastBody('POST /accounts'), {
      'type': 'bank',
      'name': 'جاري',
      'currency': 'EGP',
      'opening_balance': moneyJson(-7500),
      'opening_on': '2026-12-15',
      'institution': 'بنك مصر',
      'last_four': '4321',
      'visibility': 'private',
      'include_in_safe_to_spend': false,
    });
  });

  testWidgets('what was typed stays when another type is chosen, and only what shows is sent', (tester) async {
    final h = await openAccounts(tester);
    await openForm(tester, 'bank');
    await write(tester, 'account-name', 'مال');
    await write(tester, 'account-opening_balance', '10');
    await write(tester, 'account-institution', 'بنك');
    await tapVisible(tester, field('type'));
    await tapVisible(tester, find.byKey(const ValueKey('account-type-cash')));
    expect(field('institution'), findsNothing);
    accepts(h, accountJson('new', 'مال', type: 'cash', balance: 1000));
    await tapVisible(tester, save);
    final body = h.api.lastBody('POST /accounts');
    expect(body, containsPair('opening_balance', moneyJson(1000)));
    expect(body, containsPair('include_in_safe_to_spend', true));
    expect(body.keys, isNot(contains('institution')));
  });

  testWidgets('a whole card number never leaves the phone', (tester) async {
    final h = await openAccounts(tester);
    await openForm(tester, 'credit_card');
    await write(tester, 'account-name', 'بطاقة');
    await write(tester, 'account-opening_balance', '0');
    await write(tester, 'account-last_four', '4111 1111 1111 1111');
    await write(tester, 'account-institution', 'بنك ٤١١١١١١١');
    await tapVisible(tester, save);
    expect(find.text(t('accounts.error.last_four')), findsOneWidget);
    expect(find.text(t('accounts.error.institution')), findsOneWidget);
    expect(h.api.sent('POST /accounts'), isEmpty);
  });

  testWidgets('another currency switches a module on: a notice, new capabilities, and a way back', (tester) async {
    final h = await openAccounts(tester);
    await openForm(tester, 'cash');
    await write(tester, 'account-name', 'دنانير');
    await tapVisible(tester, field('currency'));
    await tester.tap(find.byKey(const ValueKey('pick-KWD')));
    await tester.pumpAndSettle();
    await write(tester, 'account-opening_balance', '1.5');
    accepts(h, accountJson('new', 'دنانير', type: 'cash', balance: 1500, currency: 'KWD'), ['multi_currency']);
    final asked = h.api.sent('GET /me/capabilities').length;
    await tapVisible(tester, save);
    expect(h.api.lastBody('POST /accounts'), containsPair('opening_balance', moneyJson(1500, 'KWD')));
    expect(find.textContaining(t('modules.multi_currency.name')), findsOneWidget);
    expect(h.api.sent('GET /me/capabilities').length, asked + 1);

    h.api.json('PATCH /modules/multi_currency', {
      'data': <Object>[],
      'meta': {
        'changed': ['multi_currency'],
      },
    });
    await tester.tap(find.text(t('accounts.undo')));
    await tester.pumpAndSettle();
    expect(h.api.lastBody('PATCH /modules/multi_currency'), {'enabled': false});
    expect(find.text(t('features.turned_off', params: {'module': t('modules.multi_currency.name')})), findsOneWidget);
    expect(h.api.sent('GET /me/capabilities').length, asked + 2);
  });

  testWidgets('who may not switch modules reads the notice without the way back; a refused undo says why', (
    tester,
  ) async {
    Future<Harness> add(List<String> permissions) async {
      final h = await openAccounts(tester, permissions: permissions);
      await openForm(tester, 'cash');
      await write(tester, 'account-name', 'x');
      await write(tester, 'account-opening_balance', '1');
      accepts(h, accountJson('new', 'x', type: 'cash', currency: 'USD'), ['multi_currency']);
      await tapVisible(tester, save);
      expect(find.byKey(const Key('modules-notice')), findsOneWidget);
      return h;
    }

    await add([...allAccountRights]..remove('entitlements.manage'));
    expect(find.text(t('accounts.undo')), findsNothing);
    await tester.pumpWidget(const SizedBox());

    final h = await add(allAccountRights);
    h.api.fails('PATCH /modules/multi_currency', 409, 'module_required', message: 'Still needed.');
    await tester.tap(find.text(t('accounts.undo')));
    await tester.pumpAndSettle();
    expect(find.text('Still needed.'), findsOneWidget);
  });

  testWidgets('the way back does not reach into another workspace', (tester) async {
    final h = await openAccounts(
      tester,
      prepare: (h) => h.api.json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      }),
    );
    await openForm(tester, 'cash');
    await write(tester, 'account-name', 'x');
    await write(tester, 'account-opening_balance', '1');
    accepts(h, accountJson('new', 'x', type: 'cash', currency: 'USD'), ['multi_currency']);
    await tapVisible(tester, save);
    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
    await tester.pumpAndSettle();
    await tester.tap(find.text(t('accounts.undo')));
    await tester.pumpAndSettle();
    expect(h.api.sent('PATCH /modules/multi_currency'), isEmpty);
  });

  for (final (name, lost) in <(String, http.Response Function())>[
    ('no answer', () => throw http.ClientException('lost')),
    ('a 500', () => FakeApi.error(500, 'server_error', '')),
    ('an answer nobody can read', () => FakeApi.jsonResponse({'data': null}, 201)),
  ]) {
    testWidgets('add, then $name: it may be saved, and the list behind the form is fresh', (tester) async {
      final h = await openAccounts(tester);
      await openForm(tester, 'cash');
      await write(tester, 'account-name', 'درج');
      await write(tester, 'account-opening_balance', '5');
      serveAccounts(h.api, [...someAccounts(), accountJson('new', 'درج', type: 'cash')]);
      h.api.on('POST /accounts', (_) => lost());
      await tapVisible(tester, save);
      expect(find.text(t('accounts.error.maybe_added')).hitTestable(), findsOneWidget);
      await goBack(tester);
      await answer(tester, t('leave.unsaved'));
      await scrollTo(tester, account('new'));
    });
  }

  testWidgets(
    'leaving asks first when something was typed, also while it is being saved, and the result is still said',
    (tester) async {
      final h = await openAccounts(tester);
      await openForm(tester, 'cash');
      await goBack(tester);
      expect(find.byType(AlertDialog), findsNothing, reason: 'nothing was typed');
      expect(account('cash'), findsOneWidget);

      await openForm(tester, 'cash');
      await write(tester, 'account-name', 'درج');
      await goBack(tester);
      expect(find.text(t('leave.help')), findsOneWidget);
      await answer(tester, t('leave.stay'));
      expect(find.text('درج'), findsOneWidget);

      await write(tester, 'account-opening_balance', '5');
      final late = Completer<http.Response>();
      h.api.on('POST /accounts', (_) => late.future);
      await tester.tap(save);
      await tester.pump();
      await tester.tap(find.byType(BackButton).hitTestable());
      await tester.pump(const Duration(seconds: 1));
      expect(find.text(t('leave.saving')), findsOneWidget);
      await tester.tap(find.text(t('leave.go')));
      await tester.pumpAndSettle();
      late.complete(FakeApi.error(500, 'server_error', ''));
      await tester.pumpAndSettle();
      expect(find.text(t('accounts.error.maybe_added')), findsOneWidget);
    },
  );

  /// A new account whose save has been sent and is not answered yet.
  Future<(Harness, Completer<http.Response>)> saving(WidgetTester tester, {String type = 'cash'}) async {
    final h = await openAccounts(tester, type: type == 'custody' ? 'business' : 'personal');
    await openForm(tester, type);
    if (type == 'custody') {
      h.api.json('GET /members', {
        'data': [memberJson(id: 'm1', name: 'Sara Adel', isMe: true)],
        'meta': {'next_cursor': null},
      });
      await tapVisible(tester, field('holder_user_id'));
      await tester.tap(find.text('Sara Adel').last);
      await tester.pumpAndSettle();
    }
    await write(tester, 'account-name', 'درج');
    final late = Completer<http.Response>();
    h.api.on('POST /accounts', (_) => late.future);
    await scrollTo(tester, save);
    await tester.tap(save);
    await tester.pump();
    return (h, late);
  }

  void arrives(Harness h, Completer<http.Response> late) {
    final made = accountJson('new', 'درج', type: 'cash');
    serveAccounts(h.api, [...someAccounts(), made]);
    late.complete(FakeApi.jsonResponse(created(made), 201));
  }

  testWidgets('it is saved while the question about leaving is open: the form closes with it', (tester) async {
    final (h, late) = await saving(tester);
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    expect(find.text(t('leave.saving')), findsOneWidget);
    arrives(h, late);
    await tester.pumpAndSettle();
    expect(find.byType(AlertDialog), findsNothing);
    expect(save, findsNothing, reason: 'a second Save would add it again');
    expect(find.text(t('accounts.added', params: {'name': 'درج'})), findsOneWidget);
    await scrollTo(tester, account('new'));
  });

  for (final (sheet, type) in [('currency', 'cash'), ('opening_on', 'cash'), ('holder_user_id', 'custody')]) {
    testWidgets('it is saved while the choice of $sheet is open: the form closes with it', (tester) async {
      final (h, late) = await saving(tester, type: type);
      await Scrollable.ensureVisible(tester.element(field(sheet)));
      await tester.pump();
      await tester.tap(field(sheet));
      await tester.pump(const Duration(seconds: 1));
      await tester.pump(const Duration(seconds: 1));
      expect(save.hitTestable(), findsNothing, reason: 'something is in front of the form');
      arrives(h, late);
      await tester.pumpAndSettle();
      expect(save, findsNothing);
      expect(account('cash'), findsOneWidget, reason: 'the list is in front');
    });
  }

  testWidgets('it is saved while the form is closing: only the form goes', (tester) async {
    final (h, late) = await saving(tester);
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    await tester.tap(find.text(t('leave.go')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 50));
    arrives(h, late);
    await tester.pumpAndSettle();
    expect(save, findsNothing);
    expect(accountsTab, findsOneWidget);
    expect(find.text(t('accounts.added', params: {'name': 'درج'})), findsOneWidget);
  });

  testWidgets('it fails while the question about leaving is open: the question goes and the reason stands', (
    tester,
  ) async {
    final (_, late) = await saving(tester);
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    late.complete(FakeApi.error(403, 'forbidden', ''));
    await tester.pumpAndSettle();
    expect(find.byType(AlertDialog), findsNothing);
    expect(find.text(t('error.forbidden')).hitTestable(), findsOneWidget);
    expect(find.text('درج'), findsOneWidget);
  });

  testWidgets('it is refused after the form was left: it says that nothing was saved', (tester) async {
    final (_, late) = await saving(tester);
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump(const Duration(seconds: 1));
    await tester.tap(find.text(t('leave.go')));
    await tester.pumpAndSettle();
    late.complete(FakeApi.error(403, 'forbidden', ''));
    await tester.pumpAndSettle();
    expect(find.text(t('leave.not_saved', params: {'reason': t('error.forbidden')})), findsOneWidget);
  });

  testWidgets('no amount is 0, untouched or emptied; what is no amount is refused', (tester) async {
    final h = await openAccounts(tester);
    await openForm(tester, 'bank');
    await write(tester, 'account-name', 'فارغ');
    final amount = find.descendant(of: field('opening_balance'), matching: find.byType(TextField));
    expect(tester.widget<TextField>(amount).controller!.text, isEmpty);
    expect(find.text(t('accounts.amount.help')), findsOneWidget);

    await write(tester, 'account-opening_balance', '1.2.3');
    await tapVisible(tester, save);
    expect(find.text(t('amount.number')), findsOneWidget);
    expect(h.api.sent('POST /accounts'), isEmpty);

    await write(tester, 'account-opening_balance', '');
    accepts(h, accountJson('new', 'فارغ'));
    await tapVisible(tester, save);
    expect(h.api.lastBody('POST /accounts'), containsPair('opening_balance', moneyJson(0)));
  });

  testWidgets('another workspace became the current one: nothing typed is sent to it', (tester) async {
    final h = await openAccounts(
      tester,
      prepare: (h) => h.api.json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      }),
    );
    await openForm(tester, 'cash');
    await write(tester, 'account-name', 'درج');
    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
    await tester.pumpAndSettle();
    expect(find.text(t('accounts.moved')), findsOneWidget);
    expect(save, findsNothing);
  });

  testWidgets('a message of the API stands at its field, and one without a field above the button', (tester) async {
    final h = await openAccounts(tester);
    await openForm(tester, 'bank');
    await write(tester, 'account-name', 'x');
    await write(tester, 'account-opening_balance', '1');
    void refuses(String field) => h.api.fails(
      'POST /accounts',
      422,
      'validation_failed',
      details: {
        'fields': {
          field: ['Not this one.'],
        },
      },
    );
    refuses('opening_on');
    await tapVisible(tester, save);
    expect(inside(field('opening_on'), 'Not this one.'), findsOneWidget);
    expect(find.text(t('accounts.error.check')), findsOneWidget);
    refuses('type');
    await tapVisible(tester, save);
    expect(find.text('Not this one.').hitTestable(), findsOneWidget);
  });

  group('a custody', () {
    Map<String, dynamic> members() => {
      'data': [
        memberJson(id: 'm1', name: 'كريم'),
        memberJson(id: 'm2', name: 'موقوف', status: 'suspended'),
        memberJson(id: 'm3', name: 'مدعو', status: 'invited'),
      ],
      'meta': {'next_cursor': null},
    };

    testWidgets('names an active member, and cannot be private', (tester) async {
      final h = await openAccounts(tester, type: 'business', prepare: (h) => h.api.json('GET /members', members()));
      await openForm(tester, 'custody');
      expect(field('private'), findsNothing);
      await scrollTo(tester, find.text(t('accounts.custody_shared')));
      await write(tester, 'account-name', 'الموقع');
      await write(tester, 'account-opening_balance', '500');
      await tapVisible(tester, save);
      expect(find.text(t('accounts.error.holder')), findsOneWidget);
      await tapVisible(tester, field('holder_user_id'));
      expect(find.text('موقوف'), findsNothing);
      await tester.tap(find.byKey(const ValueKey('holder-Um1')));
      await tester.pumpAndSettle();
      expect(find.text(t('accounts.error.holder')), findsNothing);
      accepts(h, accountJson('new', 'الموقع', type: 'custody', balance: 50000, holder: 'كريم'));
      await tapVisible(tester, save);
      expect(h.api.lastBody('POST /accounts'), {
        'type': 'custody',
        'name': 'الموقع',
        'currency': 'EGP',
        'opening_balance': moneyJson(50000),
        'holder_user_id': 'Um1',
        'include_in_safe_to_spend': false,
      });
    });

    testWidgets('who may not see the members can name themself', (tester) async {
      final h = await openAccounts(
        tester,
        type: 'business',
        permissions: [...allAccountRights]..remove('tenancy.view'),
      );
      await openForm(tester, 'custody');
      await tapVisible(tester, field('holder_user_id'));
      expect(find.byKey(const ValueKey('holder-01USER')), findsOneWidget);
      expect(h.api.sent('GET /members'), isEmpty);
    });

    testWidgets('the members that do not load can be asked for again', (tester) async {
      final h = await openAccounts(
        tester,
        type: 'business',
        prepare: (h) => h.api.fails('GET /members', 500, 'server_error'),
      );
      await openForm(tester, 'custody');
      await tapVisible(tester, field('holder_user_id'));
      h.api.json('GET /members', members());
      await tapVisible(tester, find.text(t('common.try_again')));
      expect(find.byKey(const ValueKey('holder-Um1')), findsOneWidget);
    });
  });

  group('changing one', () {
    Future<Harness> edit(WidgetTester tester, String id) async {
      final h = await openAccounts(tester);
      await openAccount(tester, id);
      await tapVisible(tester, field('edit'));
      return h;
    }

    testWidgets('sends only what is different, and nothing when nothing is', (tester) async {
      final h = await edit(tester, 'salary');
      expect(find.text(t('accounts.type_fixed')), findsOneWidget);
      expect(field('private'), findsNothing);
      await tapVisible(tester, save);
      expect(h.api.sent('PATCH /accounts/salary'), isEmpty);

      await tapVisible(tester, field('edit'));
      await write(tester, 'account-last_four', '');
      await write(tester, 'account-name', 'راتبي');
      h.api.json('PATCH /accounts/salary', {'data': accountJson('salary', 'راتبي', balance: 1240050)});
      await tapVisible(tester, save);
      expect(h.api.lastBody('PATCH /accounts/salary'), {'name': 'راتبي', 'last_four': null});
      expect(find.text(t('common.saved')), findsOneWidget);
    });

    testWidgets('a card shows what was owed without a minus and sends it with one', (tester) async {
      final h = await edit(tester, 'visa');
      await scrollTo(tester, field('opening_balance'));
      expect(find.text('3,500'), findsOneWidget);
      await write(tester, 'account-opening_balance', '4000');
      h.api.json('PATCH /accounts/visa', {'data': accountJson('visa', 'x', type: 'credit_card', balance: -400000)});
      await tapVisible(tester, save);
      expect(h.api.lastBody('PATCH /accounts/visa'), {'opening_balance': moneyJson(-400000)});
    });

    testWidgets('another currency reads the amount again, and one in use keeps its own', (tester) async {
      final h = await edit(tester, 'salary');
      await tapVisible(tester, field('currency'));
      await tester.tap(find.byKey(const ValueKey('pick-KWD')));
      await tester.pumpAndSettle();
      h.api.fails('PATCH /accounts/salary', 409, 'account_in_use');
      await tapVisible(tester, save);
      expect(h.api.lastBody('PATCH /accounts/salary'), {
        'currency': 'KWD',
        'opening_balance': moneyJson(5000000, 'KWD'),
      });
      expect(find.text(t('accounts.error.currency_in_use')).hitTestable(), findsOneWidget);
    });

    testWidgets('a balance that would be too large, and an account that is gone, are said in words', (tester) async {
      final h = await edit(tester, 'salary');
      await write(tester, 'account-opening_balance', '1');
      h.api.fails('PATCH /accounts/salary', 422, 'balance_out_of_range', details: {'currency': 'EGP'});
      await tapVisible(tester, save);
      expect(find.text(t('accounts.error.out_of_range')).hitTestable(), findsOneWidget);

      h.api.fails('PATCH /accounts/salary', 404, 'not_found');
      serveAccounts(h.api, [accountJson('cash', 'نقدية', type: 'cash')]);
      await tapVisible(tester, save);
      expect(find.text(t('accounts.gone')).hitTestable(), findsOneWidget);
    });

    testWidgets('an answer that is lost loads the list again', (tester) async {
      final h = await edit(tester, 'salary');
      await write(tester, 'account-name', 'راتبي');
      h.api.fails('PATCH /accounts/salary', 502, 'server_error', message: '');
      serveAccounts(h.api, [accountJson('salary', 'راتبي')]);
      await tapVisible(tester, save);
      expect(find.text(t('error.generic')), findsOneWidget);
      await goBack(tester);
      await answer(tester, t('leave.unsaved'));
      expect(find.text('راتبي'), findsOneWidget, reason: 'the account behind the form is fresh');
    });
  });
}
