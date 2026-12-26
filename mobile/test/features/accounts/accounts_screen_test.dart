import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/privacy/balance_visibility.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/accounts/data/accounts_api.dart';
import 'package:malyaty/features/currency/currency_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

/// The number a [MoneyText] inside [parent] shows.
String figure(WidgetTester tester, Finder parent) {
  final money = find.descendant(of: parent, matching: find.byType(MoneyText), matchRoot: true).first;
  return tester
      .widgetList<Text>(find.descendant(of: money, matching: find.byType(Text)))
      .map((text) => text.data!)
      .firstWhere((text) => RegExp(r'[\d•]').hasMatch(text));
}

void main() {
  final total = find.byKey(const Key('accounts-total'));

  for (final language in ['ar', 'en']) {
    String s(String key, [Map<String, Object?> params = const {}]) => t(key, language: language, params: params);

    testWidgets('the total, the groups, what is owed in words, private ones, the archive ($language)', (tester) async {
      await openAccounts(
        tester,
        language: language,
        type: 'business',
        accounts: [
          ...someAccounts(),
          accountJson('petty', 'مصاريف الموقع', type: 'custody', balance: 250000, holder: 'كريم'),
          accountJson('red', 'حساب المعاملات', balance: -7525),
        ],
        totals: totalsJson(converted: true, ratesOn: '2026-12-21', missing: ['USD']),
      );
      expect(figure(tester, total), '13,400.50');
      expect(find.text(s('accounts.total.all')), findsOneWidget);
      expect(find.textContaining('16,900.50'), findsNothing, reason: 'one number and what was taken off it');
      expect(find.textContaining(RegExp('(خصم|taking off).*3,500')), findsOneWidget);
      expect(find.text(s('accounts.total.private')), findsOneWidget);
      expect(find.textContaining('2026'), findsOneWidget, reason: 'the day of the rates');
      expect(find.textContaining('(USD)'), findsOneWidget, reason: 'a currency without a rate is named');

      for (final group in ['money', 'wallets', 'cards', 'custody']) {
        await scrollTo(tester, find.text(s('accounts.group.$group')));
      }
      await scrollTo(tester, account('visa'));
      expect(figure(tester, account('visa')), '3,500', reason: 'no minus');
      expect(inside(account('visa'), s('accounts.owed')), findsOneWidget);
      expect(figure(tester, account('red')), '-75.25');
      expect(inside(account('red'), s('accounts.below_zero')), findsOneWidget);
      expect(figure(tester, account('dollars')), '450');
      expect(inside(account('dollars'), 'USD'), findsOneWidget);
      expect(inside(account('petty'), s('accounts.held_by', {'name': 'كريم'})), findsOneWidget);
      expect(inside(account('wallet'), s('accounts.private')), findsOneWidget);
      expect(inside(account('salary'), s('accounts.private')), findsNothing);

      expect(account('old'), findsNothing);
      await tapVisible(tester, find.byKey(const Key('accounts-archive')));
      await scrollTo(tester, account('old'));
    });
  }

  testWidgets('more debts than money is said in words, and a paid card too', (tester) async {
    await openAccounts(
      tester,
      totals: totalsJson(assets: 100000),
      accounts: [
        accountJson('a', 'مدفوعة', type: 'credit_card'),
        accountJson('b', 'زائدة', type: 'credit_card', balance: 5000),
      ],
    );
    expect(find.text(t('accounts.total.owed')), findsOneWidget);
    expect(figure(tester, total), '2,500');
    expect(find.textContaining('1,000'), findsOneWidget, reason: 'what there is');
    expect(find.textContaining('3,500'), findsOneWidget, reason: 'and what is owed');
    expect(find.text(t('accounts.total.private')), findsNothing, reason: 'none of them is private');
    await scrollTo(tester, account('b'));
    expect(inside(account('a'), t('accounts.owed_nothing')), findsOneWidget);
    expect(inside(account('b'), t('accounts.paid_over')), findsOneWidget);
  });

  testWidgets('no total when nothing could be converted, and the currency is named', (tester) async {
    await openAccounts(
      tester,
      accounts: [accountJson('a', 'سودان', currency: 'SDG', balance: 100)],
      totals: totalsJson(assets: 0, debts: 0, missing: ['SDG']),
    );
    expect(total, findsNothing);
    expect(find.textContaining('(SDG)'), findsOneWidget);
  });

  testWidgets('the largest amounts fit a small phone', (tester) async {
    await openAccounts(
      tester,
      accounts: [
        accountJson('a', 'اسم طويل جدًا لحساب في بنك بعيد عن البيت والعمل', balance: 9007199254740991),
        accountJson('b', 'بطاقة', type: 'credit_card', balance: -9007199254740991),
      ],
      totals: totalsJson(assets: 9007199254740991, debts: -9007199254740991),
    );
    await scrollTo(tester, account('b'));
    expect(figure(tester, account('b')), '90,071,992,547,409.91');
    await openAccount(tester, 'a');
    expect(figure(tester, find.byKey(const Key('account-balance'))), '90,071,992,547,409.91');
  });

  testWidgets('hidden balances: no figure, and no word that gives one away', (tester) async {
    final h = await openAccounts(
      tester,
      totals: totalsJson(assets: 0),
      accounts: [...someAccounts(), accountJson('red', 'أحمر', balance: -7525)],
    );
    h.container.read(balanceHiddenProvider.notifier).set(true);
    await tester.pumpAndSettle();
    void nothingShows() {
      expect(find.textContaining('75'), findsNothing);
      expect(find.textContaining('3,500'), findsNothing);
      for (final key in ['accounts.owed', 'accounts.below_zero', 'accounts.total.owed', 'accounts.total.all']) {
        expect(find.text(t(key)), findsNothing, reason: key);
      }
    }

    nothingShows();
    await scrollTo(tester, account('red'));
    nothingShows();
    await openAccount(tester, 'visa');
    nothingShows();

    // The form shows the opening balance only when it is asked for.
    await tapVisible(tester, find.byKey(const Key('account-edit')));
    expect(find.byKey(const Key('account-opening_balance')), findsNothing);
    await tapVisible(tester, find.text(t('accounts.opening_reveal')));
    await scrollTo(tester, find.byKey(const Key('account-opening_balance')));
  });

  testWidgets('a viewer reads: no way to add or change, and it says why', (tester) async {
    await openAccounts(tester, permissions: const ['accounts.view']);
    expect(find.text(t('accounts.read_only')), findsOneWidget);
    expect(find.byKey(const Key('accounts-add')), findsNothing);
    await openAccount(tester, 'salary');
    for (final key in ['edit', 'visibility', 'archive', 'delete']) {
      expect(find.byKey(Key('account-$key')), findsNothing, reason: key);
    }
    await scrollTo(tester, find.text(t('accounts.fixed_help')));
  });

  testWidgets('403: a sentence and nothing to press', (tester) async {
    await openAccounts(tester, prepare: (h) => h.api.fails('GET /accounts', 403, 'forbidden', message: ''));
    expect(find.text(t('error.forbidden')), findsOneWidget);
    expect(find.byKey(const Key('accounts-add')), findsNothing);
    expect(find.text(t('common.try_again')), findsNothing);
  });

  testWidgets('loading, an error with a way to try again, an answer nobody can read, and empty', (tester) async {
    final first = Completer<http.Response>();
    final h = await openAccounts(tester, prepare: (h) => h.api.on('GET /accounts', (_) => first.future));
    expect(find.bySemanticsLabel(t('common.loading')), findsOneWidget);
    first.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    expect(find.text(t('error.generic')), findsOneWidget);

    h.api.json('GET /accounts', {'data': null});
    await tapVisible(tester, find.text(t('common.try_again')));
    expect(find.text(t('error.generic')), findsOneWidget, reason: 'it must not look like "no accounts"');

    serveAccounts(h.api, []);
    await tapVisible(tester, find.text(t('common.try_again')));
    expect(find.text(t('accounts.empty')), findsOneWidget);
    await tapVisible(tester, find.text(t('accounts.add')));
    expect(find.text(t('accounts.type_question')), findsOneWidget);
  });

  testWidgets('every page is loaded', (tester) async {
    await openAccounts(
      tester,
      prepare: (h) => h.api.on('GET /accounts', (r) {
        final query = r.url.queryParameters;
        final archived = query['filter[is_archived]'] == 'true';
        return FakeApi.jsonResponse({
          'data': [if (!archived) query['cursor'] == null ? accountJson('one', 'الأول') : accountJson('two', 'الثاني')],
          'meta': {'next_cursor': archived || query['cursor'] != null ? null : 'next', 'totals': totalsJson()},
        });
      }),
    );
    await scrollTo(tester, account('one'));
    await scrollTo(tester, account('two'));
  });

  testWidgets('without a connection the last answer is shown with a notice, for this user and workspace only', (
    tester,
  ) async {
    final h = accountsHarness()..api.offline = false;
    await h.pump(tester);
    await tester.tap(accountsTab);
    await tester.pumpAndSettle();
    expect(h.prefs.values.keys, contains('cache.accounts.01WSHOME.01USER'));

    final kept = {
      for (final entry in h.prefs.values.entries)
        if (entry.key.startsWith('cache.accounts')) entry.key: entry.value,
    };
    h.api.offline = true;
    h.container.invalidate(accountsLoaderProvider);
    await tester.pumpAndSettle();
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(figure(tester, total), '13,400.50');
    expect(h.prefs.values['cache.accounts.01WSHOME.01USER'], kept['cache.accounts.01WSHOME.01USER']);
  });

  testWidgets('a start without a connection shows what the phone kept', (tester) async {
    final before = accountsHarness();
    await before.pump(tester);
    await tester.tap(accountsTab);
    await tester.pumpAndSettle();
    final kept = before.prefs.values['cache.accounts.01WSHOME.01USER']!;
    await tester.pumpWidget(const SizedBox());

    final h = await openAccounts(
      tester,
      prepare: (h) {
        h.prefs.values['cache.accounts.01WSHOME.01USER'] = kept;
        h.api.fails('GET /accounts', 503, 'server_error');
      },
    );
    expect(find.text(t('home.offline')), findsOneWidget);
    await scrollTo(tester, account('salary'));
    expect(h.api.sent('GET /accounts'), isNotEmpty);
  });

  testWidgets('what the API refused does not come back while it is out of reach, nor from the phone', (tester) async {
    final h = await openAccounts(tester);
    expect(total, findsOneWidget);
    expect(h.prefs.values['cache.accounts.01WSHOME.01USER'], contains('salary'));

    h.api.fails('GET /accounts', 403, 'forbidden', message: '');
    h.container.invalidate(accountsLoaderProvider);
    await tester.pumpAndSettle();
    expect(find.text(t('error.forbidden')), findsOneWidget);
    expect(h.prefs.values['cache.accounts.01WSHOME.01USER'], isNot(contains('salary')));

    final late = Completer<http.Response>();
    h.api.on('GET /accounts', (_) => late.future);
    h.container.invalidate(accountsLoaderProvider);
    await tester.pump();
    expect(total, findsNothing, reason: 'also while it loads again');
    late.completeError(http.ClientException('lost'));
    await tester.pumpAndSettle();
    expect(total, findsNothing);
    expect(find.text(t('error.forbidden')), findsOneWidget);

    // Nor when somebody records something, until the API answers again.
    h.container.read(accountsLoaderProvider.notifier).balancesChanged();
    await tester.pumpAndSettle();
    expect(total, findsNothing);
    serveAccounts(h.api, someAccounts());
    h.container.invalidate(accountsLoaderProvider);
    await tester.pumpAndSettle();
    expect(total, findsOneWidget);
  });

  testWidgets('a start without a connection after a refusal shows nothing of the phone', (tester) async {
    await openAccounts(
      tester,
      prepare: (h) {
        h.prefs.values['cache.accounts.01WSHOME.01USER'] = '{}';
        h.api.fails('GET /accounts', 503, 'server_error');
      },
    );
    expect(total, findsNothing);
    expect(find.text(t('accounts.empty')), findsNothing);
    expect(find.text(t('common.try_again')), findsOneWidget);
  });

  testWidgets('what was saved stays when the list cannot load again, and the old total goes', (tester) async {
    final h = await openAccounts(tester);
    h.api
      ..json('PATCH /accounts/salary', {'data': accountJson('salary', 'اسم جديد', balance: 7700)})
      ..fails('GET /accounts', 500, 'server_error');
    await h.container.read(accountsLoaderProvider.notifier).save('salary', {'name': 'اسم جديد'});
    await tester.pumpAndSettle();
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(find.byKey(const Key('accounts-total-unknown')), findsOneWidget);
    expect(total, findsNothing);
    await scrollTo(tester, find.text('اسم جديد'));
    expect(find.text('حساب الراتب'), findsNothing);
  });

  testWidgets('another feature moved balances: everything loads again, also when a load is on its way', (tester) async {
    final h = await openAccounts(tester);
    final slow = Completer<void>();
    h.api.on('GET /accounts', (r) async {
      await slow.future;
      return accountsAnswer(r, someAccounts(), totals: totalsJson(assets: 100, debts: 0));
    });
    final loader = h.container.read(accountsLoaderProvider.notifier)..refresh();
    await tester.pump();
    serveAccounts(h.api, [
      accountJson('salary', 'حساب الراتب', balance: 990000),
    ], totals: totalsJson(assets: 990000, debts: 0));
    loader.balancesChanged();
    await tester.pumpAndSettle();
    expect(figure(tester, total), '9,900');
    slow.complete();
    await tester.pumpAndSettle();
    expect(figure(tester, total), '9,900', reason: 'the older answer came last');
    expect(h.prefs.values['cache.accounts.01WSHOME.01USER'], contains('990000'));
  });

  testWidgets('an own exchange rate changes the total', (tester) async {
    final h = await openAccounts(tester);
    serveAccounts(h.api, someAccounts(), totals: totalsJson(assets: 200000, debts: 0));
    h.api.json('PUT /exchange-rates/override', {'data': null});
    await h.container
        .read(rateChangesProvider.notifier)
        .set(on: '2026-12-22', foreign: 'USD', base: 'USD', quote: 'EGP', rate: '50');
    await tester.pumpAndSettle();
    expect(figure(tester, total), '2,000');
  });

  testWidgets('another workspace never sees the accounts of the last one, also when a write answers late', (
    tester,
  ) async {
    final second = Completer<http.Response>();
    final late = Completer<http.Response>();
    final h = accountsHarness();
    h.api
      ..json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      })
      ..on('GET /accounts', (r) async {
        if (r.headers['X-Workspace-Id'] != '01WSSHOP') return accountsAnswer(r, someAccounts());
        await second.future;
        return accountsAnswer(r, [accountJson('till', 'درج المحل')]);
      })
      ..on('PATCH /accounts/salary', (_) => late.future);
    await h.pump(tester);
    final seen = h.container.listen(accountsProvider, (_, _) {});
    await tester.pumpAndSettle();
    expect(seen.read().value!.find('salary'), isNotNull);

    final write = h.container.read(accountsLoaderProvider.notifier).save('salary', {'name': 'x'});
    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
    await tester.pumpAndSettle();
    expect(seen.read().isLoading, isTrue);
    expect(seen.read().hasValue, isFalse);
    second.complete(FakeApi.jsonResponse(null));
    await tester.pumpAndSettle();
    expect(seen.read().value!.all.single.id, 'till');
    late.complete(FakeApi.jsonResponse({'data': accountJson('salary', 'x')}));
    await write;
    await tester.pumpAndSettle();
    expect(seen.read().value!.all.single.id, 'till');
    expect(h.prefs.values.keys, containsAll(['cache.accounts.01WSHOME.01USER', 'cache.accounts.01WSSHOP.01USER']));
  });

  test('an account that is in both answers is listed once', () {
    final list = AccountsApi.parseList({
      'data': [accountJson('a', 'A')],
    });
    expect(list.all, hasLength(1));
    expect(list.totals, isNull);
    expect(list.hasTotal, isFalse);
  });

  group('the tile on the home screen', () {
    final tile = find.byKey(const Key('account-balances'));

    for (final language in ['ar', 'en']) {
      testWidgets('shows the total, follows a pull, and opens the accounts ($language)', (tester) async {
        final h = accountsHarness(
          language: language,
          widget: true,
          totals: totalsJson(missing: ['USD']),
        );
        await h.pump(tester, small: true);
        expect(inside(tile, t('accounts.tile.label', language: language)), findsOneWidget);
        expect(figure(tester, tile), '13,400.50');
        expect(
          inside(tile, t('accounts.tile.missing', language: language, params: {'currencies': 'USD'})),
          findsOneWidget,
        );

        serveAccounts(h.api, someAccounts(), totals: totalsJson(assets: 100000));
        await tester.fling(find.byType(ListView).first, const Offset(0, 400), 1200);
        await tester.pumpAndSettle();
        expect(figure(tester, tile), '2,500');
        // Not "You owe 2,500": 3,500 is owed.
        expect(
          inside(tile, language == 'ar' ? 'ما عليك أكثر مما معك بـ' : 'You owe more than you have, by'),
          findsOneWidget,
        );

        await tester.tap(tile);
        await tester.pumpAndSettle();
        expect(find.byType(AccountRow), findsWidgets);
      });
    }

    testWidgets('empty, failed and hidden', (tester) async {
      final h = accountsHarness(widget: true, accounts: []);
      await h.pump(tester, small: true);
      expect(inside(tile, t('accounts.tile.empty')), findsOneWidget);

      serveAccounts(h.api, someAccounts(), totals: totalsJson(assets: 0));
      h.container.read(accountsLoaderProvider.notifier).balancesChanged();
      h.container.read(balanceHiddenProvider.notifier).set(true);
      await tester.pumpAndSettle();
      expect(figure(tester, tile), '••••');
      expect(inside(tile, t('accounts.total.owed')), findsNothing);
    });

    testWidgets('says that it could not load, and the screen behind it tries again', (tester) async {
      final h = accountsHarness(widget: true)..api.fails('GET /accounts', 500, 'server_error');
      await h.pump(tester);
      expect(inside(tile, t('accounts.tile.failed')), findsOneWidget);
      serveAccounts(h.api, someAccounts());
      await tester.tap(tile);
      await tester.pumpAndSettle();
      expect(total, findsOneWidget);
    });
  });
}
