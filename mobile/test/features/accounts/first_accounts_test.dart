import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/accounts/presentation/first_accounts_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  Finder row(String key) => find.byKey(ValueKey('start-$key'));
  Finder amount(String key) => find.byKey(ValueKey('start-$key-amount'));
  final screen = find.byType(FirstAccountsScreen);

  Future<void> fill(WidgetTester tester, String key, String value) async {
    await scrollTo(tester, find.byKey(ValueKey('start-$key')));
    await tester.ensureVisible(find.byKey(ValueKey('start-$key')));
    await tester.enterText(
      find.descendant(of: find.byKey(ValueKey('start-$key')), matching: find.byType(TextField)),
      value,
    );
    await tester.pumpAndSettle();
  }

  Future<void> save(WidgetTester tester) async {
    await tester.tap(find.byKey(const Key('start-save')));
    await tester.pumpAndSettle();
  }

  List<Map<String, dynamic>> sent(Harness h) => [
    for (final request in h.api.sent('POST /accounts')) jsonDecode(request.body) as Map<String, dynamic>,
  ];

  /// A user without a workspace makes one for [persona]. The API keeps what is added; [refuse] answers instead of it.
  Future<Harness> start(
    WidgetTester tester, {
    String language = 'ar',
    String persona = 'freelancer',
    List<String> permissions = allAccountRights,
    List<Map<String, dynamic>>? accounts,
    int? Function(Map<String, dynamic> body)? refuse,
  }) async {
    final there = accounts ?? <Map<String, dynamic>>[];
    final h = accountsHarness(language: language, permissions: permissions, accounts: there);
    h.api
      ..json('GET /me/workspaces', {'data': <Object>[]})
      ..json('POST /workspaces', {'data': workspaceJson(persona: persona)}, status: 201)
      ..on('POST /accounts', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        final status = refuse?.call(body);
        if (status == 422) {
          return FakeApi.error(422, 'validation_failed', 'Check it.', {
            'fields': {
              'name': ['Taken.'],
            },
          });
        }
        final saved = accountJson(
          'n${there.length}',
          body['name'] as String,
          type: body['type'] as String,
          currency: body['currency'] as String,
        );
        there.add(saved);
        if (status != null) return FakeApi.error(status, 'server_error', 'Broken.');
        return FakeApi.jsonResponse({
          'data': saved,
          'meta': {'modules_enabled': <String>[]},
        }, 201);
      });
    await h.pump(tester, small: true);
    await tapVisible(tester, find.byKey(ValueKey('workspace-persona-$persona')));
    await tapVisible(tester, find.byKey(const Key('workspace-create')));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('a freelancer ticks what they use and starts with it ($language)', (tester) async {
      final h = await start(tester, language: language);
      expect(screen, findsOneWidget);
      expect(amount('cash'), findsOneWidget, reason: 'cash is ticked');
      expect(amount('bank'), findsNothing);
      await fill(tester, 'cash-amount', '1500');
      await tapVisible(tester, row('foreign'));
      await fill(tester, 'foreign-name', 'Payoneer');
      await fill(tester, 'foreign-amount', '200.50');
      expect(tester.takeException(), isNull);
      await save(tester);
      expect(sent(h), [
        {
          'type': 'cash',
          'name': t('accounts.start.name.cash', language: language),
          'currency': 'EGP',
          'opening_balance': {'amount': 150000, 'currency': 'EGP'},
        },
        {
          'type': 'bank',
          'name': 'Payoneer',
          'currency': 'USD',
          'opening_balance': {'amount': 20050, 'currency': 'USD'},
        },
      ]);
      expect(screen, findsNothing);
      expect(find.text(t('accounts.start.done', language: language)), findsOneWidget);
    });
  }

  testWidgets('personal money has no account in another currency, and "later" leaves without adding', (tester) async {
    final h = await start(tester, persona: 'essentials');
    expect(row('wallet'), findsOneWidget);
    expect(row('foreign'), findsNothing);
    await tester.tap(find.byKey(const Key('start-later')));
    await tester.pumpAndSettle();
    expect(screen, findsNothing);
    expect(sent(h), isEmpty);
  });

  testWidgets('a name and a readable amount are needed, and nothing ticked is nothing to add', (tester) async {
    final h = await start(tester, persona: 'essentials');
    await fill(tester, 'cash-name', ' ');
    await save(tester);
    expect(find.text(text('validation.required')), findsOneWidget);
    await fill(tester, 'cash-name', 'Drawer');
    await fill(tester, 'cash-amount', '1.234');
    await save(tester);
    expect(sent(h), isEmpty);
    await tapVisible(tester, row('cash'));
    await save(tester);
    expect(sent(h), isEmpty);
    expect(screen, findsOneWidget);
  });

  testWidgets('what was added stays added when the next one fails, and is not sent again', (tester) async {
    var refuse = true;
    final h = await start(tester, refuse: (body) => refuse && body['type'] == 'bank' ? 422 : null);
    await tapVisible(tester, row('bank'));
    await save(tester);
    expect(find.text(t('accounts.added', params: {'name': t('accounts.start.name.cash')})), findsOneWidget);
    expect(find.text('Taken.'), findsOneWidget);
    refuse = false;
    await save(tester);
    expect([for (final body in sent(h)) body['type']], ['cash', 'bank', 'bank']);
    expect(screen, findsNothing);
  });

  testWidgets('an answer that is lost: the account is looked for, and not added twice', (tester) async {
    final h = await start(tester, refuse: (body) => body['type'] == 'cash' ? 500 : null);
    await tapVisible(tester, row('bank'));
    await save(tester);
    expect([for (final body in sent(h)) body['type']], ['cash', 'bank']);
    expect(screen, findsNothing);
  });

  testWidgets('it closes itself where there is nothing to start', (tester) async {
    await start(tester, accounts: someAccounts());
    expect(screen, findsNothing);
    await tester.pumpWidget(const SizedBox());
    await start(tester, permissions: const ['accounts.view']);
    expect(screen, findsNothing);
  });

  test('it is the first step of a new workspace', () => expect(accountsFeature.firstStep, isNotNull));
}
