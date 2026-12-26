import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

Finder button(String name) => find.byKey(Key('account-$name'));

void main() {
  for (final language in ['ar', 'en']) {
    String s(String key, [Map<String, Object?> params = const {}]) => t(key, language: language, params: params);

    testWidgets('its balance and its details ($language)', (tester) async {
      await openAccounts(tester, language: language);
      await openAccount(tester, 'salary');
      expect(find.text(s('accounts.type.bank')), findsOneWidget);
      expect(find.text('حساب الراتب'), findsOneWidget);
      for (final words in ['البنك الأهلي', s('accounts.opening'), s('accounts.seen_by_all'), s('accounts.yes')]) {
        await scrollTo(tester, find.text(words));
      }
      expect(find.textContaining('1234'), findsOneWidget);
    });

    testWidgets('hiding and sharing are explained before they happen ($language)', (tester) async {
      final h = await openAccounts(tester, language: language);
      await openAccount(tester, 'salary');
      await tapVisible(tester, button('visibility'));
      expect(find.text(s('accounts.hide_help')), findsOneWidget);
      await answer(tester, s('common.cancel'));
      expect(h.api.sent('PATCH /accounts/salary'), isEmpty);

      final hidden = accountJson('salary', 'حساب الراتب', private: true);
      h.api.json('PATCH /accounts/salary', {'data': hidden});
      serveAccounts(h.api, [hidden]);
      await tapVisible(tester, button('visibility'));
      await answer(tester, s('accounts.hide'));
      expect(h.api.lastBody('PATCH /accounts/salary'), {'visibility': 'private'});
      expect(find.text(s('accounts.hide_done', {'name': 'حساب الراتب'})), findsOneWidget);

      h.api.json('PATCH /accounts/salary', {'data': accountJson('salary', 'حساب الراتب')});
      await tapVisible(tester, button('visibility'));
      expect(find.text(s('accounts.share_help')), findsOneWidget);
      await answer(tester, s('accounts.share'));
      expect(h.api.lastBody('PATCH /accounts/salary'), {'visibility': 'workspace'});
    });
  }

  testWidgets('to the archive and back', (tester) async {
    final h = await openAccounts(tester);
    await openAccount(tester, 'salary');
    // Before the answers change: the way there also pulls the page down, which loads it again.
    await scrollTo(tester, button('archive'));
    final put = accountJson('salary', 'حساب الراتب', archived: true);
    h.api.json('POST /accounts/salary/archive', {'data': put});
    serveAccounts(h.api, [put]);
    await tapVisible(tester, button('archive'));
    expect(find.text(t('accounts.archive_help')), findsOneWidget);
    await answer(tester, t('accounts.archive'));
    expect(find.text(t('accounts.archived_done', params: {'name': 'حساب الراتب'})), findsOneWidget);
    await scrollTo(tester, find.text(t('accounts.archived_notice')));
    expect(button('archive'), findsNothing);

    await scrollTo(tester, button('restore'));
    h.api.json('PATCH /accounts/salary', {'data': accountJson('salary', 'حساب الراتب')});
    serveAccounts(h.api, someAccounts());
    await tapVisible(tester, button('restore'));
    expect(find.text(t('accounts.restore_help')), findsOneWidget);
    await answer(tester, t('accounts.restore'));
    expect(h.api.lastBody('PATCH /accounts/salary'), {'is_archived': false});
    expect(find.text(t('accounts.archived_notice')), findsNothing);
  });

  testWidgets('deleting asks, and goes back to a list without it', (tester) async {
    final h = await openAccounts(tester);
    await openAccount(tester, 'cash');
    await scrollTo(tester, button('delete'));
    h.api.noContent('DELETE /accounts/cash');
    serveAccounts(h.api, someAccounts().where((a) => a['id'] != 'cash').toList());
    await tapVisible(tester, button('delete'));
    await answer(tester, t('accounts.delete'));
    expect(find.text(t('accounts.deleted', params: {'name': 'نقدية البيت'})), findsOneWidget);
    expect(find.byKey(const Key('accounts-total')), findsOneWidget);
    expect(account('cash'), findsNothing);
  });

  testWidgets('one in use is not deleted but offered for the archive', (tester) async {
    final h = await openAccounts(tester);
    await openAccount(tester, 'salary');
    h.api
      ..fails('DELETE /accounts/salary', 409, 'account_in_use')
      ..json('POST /accounts/salary/archive', {'data': accountJson('salary', 'حساب الراتب', archived: true)});
    await tapVisible(tester, button('delete'));
    await answer(tester, t('accounts.delete'));
    expect(find.text(t('accounts.in_use_archive')), findsOneWidget);
    await answer(tester, t('accounts.archive'));
    expect(h.api.sent('POST /accounts/salary/archive'), hasLength(1));
  });

  testWidgets('one in use that is in the archive already stays there, in words', (tester) async {
    final h = await openAccounts(tester);
    await tapVisible(tester, find.byKey(const Key('accounts-archive')));
    await openAccount(tester, 'old');
    h.api.fails('DELETE /accounts/old', 409, 'account_in_use');
    await tapVisible(tester, button('delete'));
    await answer(tester, t('accounts.delete'));
    expect(find.text(t('accounts.error.in_use')).hitTestable(), findsOneWidget);
  });

  testWidgets('only what `can` allows', (tester) async {
    await openAccounts(
      tester,
      accounts: [
        {
          ...accountJson('mine', 'حسابي'),
          'can': {'update': true, 'delete': false, 'archive': true, 'change_visibility': false},
        },
      ],
    );
    await openAccount(tester, 'mine');
    expect(button('edit'), findsOneWidget);
    await scrollTo(tester, button('archive'));
    expect(button('visibility'), findsNothing);
    expect(button('delete'), findsNothing);
  });

  testWidgets('a lost answer loads the account again; one that is gone says so', (tester) async {
    final h = await openAccounts(tester);
    await openAccount(tester, 'salary');
    await scrollTo(tester, button('archive'));
    h.api.on('POST /accounts/salary/archive', (_) => throw http.ClientException('lost'));
    serveAccounts(h.api, [accountJson('salary', 'حساب الراتب', archived: true)]);
    await tapVisible(tester, button('archive'));
    await answer(tester, t('accounts.archive'));
    expect(find.text(t('error.network')).hitTestable(), findsOneWidget);
    await scrollTo(tester, find.text(t('accounts.archived_notice')));

    serveAccounts(h.api, []);
    h.container.invalidate(accountsLoaderProvider);
    await tester.pumpAndSettle();
    expect(find.text(t('accounts.gone')), findsOneWidget);
  });

  testWidgets('a question left open while the workspace changes sends nothing', (tester) async {
    final h = await openAccounts(
      tester,
      prepare: (h) => h.api.json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      }),
    );
    await openAccount(tester, 'salary');
    await tapVisible(tester, button('delete'));
    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
    await tester.pumpAndSettle();
    await answer(tester, t('accounts.delete'));
    expect(h.api.sent('DELETE /accounts/salary'), isEmpty);
  });

  group('the picker', () {
    /// Opens it over the list, and returns what was picked.
    Future<List<Account?>> open(WidgetTester tester, {String? currentId, Set<String> exclude = const {}}) async {
      final picked = <Account?>[];
      pickAccount(
        tester.element(find.byType(AccountRow).first),
        title: 'من أي حساب؟',
        currentId: currentId,
        exclude: exclude,
      ).then(picked.add).ignore();
      await tester.pumpAndSettle();
      return picked;
    }

    Finder row(String id) => find.byKey(ValueKey('pick-$id'));

    for (final language in ['ar', 'en']) {
      testWidgets('offers the accounts in use with their balance, and marks private ones ($language)', (tester) async {
        await openAccounts(tester, language: language);
        final picked = await open(tester, currentId: 'salary', exclude: {'cash'});
        expect(find.text('من أي حساب؟'), findsOneWidget);
        expect(row('cash'), findsNothing);
        expect(row('old'), findsNothing);
        expect(find.byKey(const Key('account-search')), findsNothing, reason: 'few enough to see');
        expect(
          find.bySemanticsLabel(RegExp('حساب الراتب[^]*${t('common.selected', language: language)}')),
          findsOneWidget,
        );
        await scrollTo(tester, row('wallet'));
        expect(inside(row('wallet'), t('accounts.private', language: language)), findsOneWidget);
        await scrollTo(tester, row('visa'));
        expect(inside(row('visa'), t('accounts.owed', language: language)), findsOneWidget);
        await tester.tap(row('visa'));
        await tester.pumpAndSettle();
        expect(picked.single!.id, 'visa');
      });
    }

    testWidgets('keeps an archived account that the record has already', (tester) async {
      await openAccounts(tester);
      await open(tester, currentId: 'old');
      await scrollTo(tester, row('old'));
      expect(inside(row('old'), t('accounts.in_archive')), findsOneWidget);
    });

    testWidgets('searches a long list, an exact name first', (tester) async {
      await openAccounts(
        tester,
        accounts: [for (var i = 0; i < 8; i++) accountJson('a$i', 'بنك مصر $i'), accountJson('exact', 'بنك مصر')],
      );
      await open(tester);
      await type(tester, 'account-search', 'بنك مصر');
      await tester.pumpAndSettle();
      expect(tester.widget<AccountRow>(find.byType(AccountRow).hitTestable().first).account.id, 'exact');
      await type(tester, 'account-search', 'zzz');
      await tester.pumpAndSettle();
      expect(find.text(t('common.no_match')), findsOneWidget);
    });

    testWidgets('nothing else to choose; a new account is picked at once', (tester) async {
      final h = await openAccounts(tester, accounts: [accountJson('only', 'الوحيد')]);
      final picked = await open(tester, exclude: {'only'});
      expect(find.text(t('accounts.pick_no_other')), findsOneWidget);
      await tapVisible(tester, find.byKey(const Key('account-picker-add')));
      await tapVisible(tester, find.byKey(const ValueKey('account-type-cash')));
      await write(tester, 'account-name', 'درج');
      await write(tester, 'account-opening_balance', '0');
      h.api.json('POST /accounts', {
        'data': accountJson('new', 'درج', type: 'cash'),
        'meta': {'modules_enabled': <String>[]},
      }, status: 201);
      await tapVisible(tester, find.byKey(const Key('account-save')));
      expect(picked.single!.id, 'new');
    });

    testWidgets('says that it has no connection, and offers no new account to who may not add one', (tester) async {
      final h = await openAccounts(tester, permissions: const ['accounts.view']);
      h.api.offline = true;
      await open(tester);
      expect(find.text(t('home.offline')).hitTestable(), findsOneWidget);
      expect(find.byKey(const Key('account-picker-add')), findsNothing);
    });
  });
}
