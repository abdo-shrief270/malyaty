import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart' show TextField;

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  const list = 'GET /transactions';

  for (final language in ['ar', 'en']) {
    testWidgets('the list groups by day and says in words what each one is ($language)', (tester) async {
      final h = EntriesHarness(language: language);
      await h.openList(tester);
      String say(String key, [Map<String, Object?> params = const {}]) => t(key, language: language, params: params);

      // The totals are the API's, not a sum of what is shown.
      await scrollTo(tester, byKey('transactions-totals'));
      expect(inside('transactions-totals', '9,000'), findsOneWidget);
      expect(inside('transactions-totals', '120.50'), findsOneWidget);
      await scrollTo(tester, byKey('transaction-e1'));
      expect(find.text(say('transactions.today')), findsOneWidget);
      expect(inside('transaction-e1', 'غداء مع الفريق'), findsOneWidget);
      expect(inside('transaction-e1', 'الطعام · نقدية البيت'), findsOneWidget);
      await scrollTo(tester, byKey('transaction-e3'));
      expect(inside('transaction-e3', say('transactions.status.waiting')), findsOneWidget);
      await scrollTo(tester, byKey('transaction-m-out'));
      expect(inside('transaction-m-out', say('transactions.moved_to', {'account': 'نقدية البيت'})), findsOneWidget);
      await scrollTo(tester, byKey('transaction-m-in'));
      expect(inside('transaction-m-in', say('transactions.moved_from', {'account': 'حساب الراتب'})), findsOneWidget);
      await scrollTo(tester, byKey('transaction-e4'));
      expect(find.text(say('transactions.yesterday')), findsOneWidget);
      expect(inside('transaction-e4', say('transactions.status.draft')), findsOneWidget);
      expect(byKey('transaction-e5'), findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a transfer to a hidden account says so and names nothing', (tester) async {
    final h = EntriesHarness()..entries = transferJson(hidden: true);
    await h.openList(tester);
    await scrollTo(tester, byKey('transaction-m-out'));
    expect(inside('transaction-m-out', t('transactions.moved_to_hidden')), findsOneWidget);
  });

  testWidgets('search, type and filters are asked of the API, shown in words and cleared with one tap', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    Map<String, String> asked() => h.api.sent(list).last.url.queryParameters;

    await search(tester, 'transactions-search', 'راتب');
    expect(asked()['filter[search]'], 'راتب');
    expect(byKey('transaction-e1'), findsNothing);
    await search(tester, 'transactions-search', '');

    await tapKey(tester, 'only-expense');
    expect(asked()['filter[type]'], 'expense');
    await tapKey(tester, 'transactions-filter');
    // Received money has no place in what was spent.
    expect(byKey('filter-category-income'), findsNothing);
    await tapKey(tester, 'filter-status-cancelled');
    await tapKey(tester, 'filter-account');
    await tapText(tester, 'نقدية البيت');
    await tapKey(tester, 'filter-category-expense');
    await tapText(tester, 'البيت');
    await tapKey(tester, 'filter-tag');
    await tapText(tester, 'الساحل');
    await tapKey(tester, 'tag-picker-done');
    await fill(tester, 'filter-least', '10');
    await fill(tester, 'filter-most', '200');
    await tapKey(tester, 'filter-apply');
    expect(asked(), containsPair('filter[status]', 'void'));
    expect(asked(), containsPair('filter[account_id]', 'cash'));
    expect(asked(), containsPair('filter[category_id]', 'home'));
    expect(asked(), containsPair('filter[tag_id]', 't2'));
    expect(asked(), containsPair('filter[amount][from]', '1000'));
    expect(asked(), containsPair('filter[amount][to]', '20000'));
    expect(asked(), containsPair('filter[amount][currency]', 'EGP'));
    expect(inside('filter-words', 'نقدية البيت'), findsOneWidget);
    await scrollTo(tester, byKey('transaction-e5'));
    expect(inside('transaction-e5', t('transactions.status.cancelled')), findsOneWidget);

    await tapKey(tester, 'filter-clear');
    expect(byKey('filter-clear'), findsNothing);
    expect(byKey('filter-words'), findsNothing);
    await scrollTo(tester, byKey('transaction-e1'));
    expect(byKey('transaction-e5'), findsNothing);
  });

  for (final (language, words) in [
    ('ar', 'المعاملة المقسّمة تُحسب هنا بمبلغها كله.'),
    ('en', 'A split transaction counts here with its whole amount.'),
  ]) {
    testWidgets('the totals of a category say that a split one counts whole ($language)', (tester) async {
      final h = EntriesHarness(language: language);
      await h.openList(tester);
      await scrollTo(tester, byKey('transactions-totals'));
      expect(find.text(words), findsNothing);
      await tapKey(tester, 'transactions-filter');
      await tapKey(tester, 'filter-category-expense');
      await tapText(tester, 'البيت');
      await tapKey(tester, 'filter-apply');
      await scrollTo(tester, byKey('transactions-totals'));
      expect(inside('transactions-totals', words), findsOneWidget);
    });
  }

  testWidgets('without a category stands instead of one, and turned amounts are refused', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    await tapKey(tester, 'transactions-filter');
    await tapKey(tester, 'filter-without-category');
    await fill(tester, 'filter-least', '20');
    await fill(tester, 'filter-most', '10');
    await tapKey(tester, 'filter-apply');
    expect(find.text(t('transactions.filter.amounts_turned')), findsOneWidget);
    await fill(tester, 'filter-most', '');
    await tapKey(tester, 'filter-apply');
    final asked = h.api.sent(list).last.url.queryParameters;
    expect(asked['filter[uncategorised]'], 'true');
    expect(asked['filter[amount][from]'], '2000');
    expect(asked, isNot(contains('filter[amount][to]')));
  });

  testWidgets('more pages come behind a button, and a failed one is tried again', (tester) async {
    final h = EntriesHarness()..pageSize = 3;
    await h.openList(tester);
    h.api.offline = true;
    await tapKey(tester, 'feed-more');
    expect(find.text(t('error.network')), findsOneWidget);
    h.api.offline = false;
    await tapKey(tester, 'feed-more');
    await scrollTo(tester, byKey('transaction-e4'));
    expect(byKey('feed-more'), findsNothing);
  });

  testWidgets('it opens with what another screen asked for, and a new one starts from it', (tester) async {
    final h = EntriesHarness();
    await h.start(
      tester,
      (context) => openTransactions(context, const TransactionQuery(account: (id: 'salary', name: 'حساب الراتب'))),
    );
    expect(h.api.sent(list).last.url.queryParameters['filter[account_id]'], 'salary');
    await tapKey(tester, 'transactions-add');
    expect(inside('entry-account', 'حساب الراتب'), findsOneWidget);
  });

  testWidgets('empty, refused and failing are different, and each says what to do', (tester) async {
    final h = EntriesHarness()..entries = [];
    await h.openList(tester);
    expect(find.text(t('transactions.empty')), findsOneWidget);
    expect(byKey('transactions-totals'), findsNothing);
    await tapKey(tester, 'only-income');
    expect(find.text(t('transactions.empty_filter')), findsOneWidget);

    h.api.fails(list, 500, 'server_error');
    await tapKey(tester, 'only-transfer');
    expect(find.text(t('common.try_again')), findsOneWidget);
    h.api.fails(list, 403, 'forbidden');
    await tapText(tester, t('common.try_again'));
    expect(find.text(t('common.try_again')), findsNothing);
    expect(byKey('transactions-add'), findsNothing);
  });

  testWidgets('somebody who only looks sees no button that would be refused', (tester) async {
    final h = EntriesHarness(permissions: viewerRights);
    await h.openList(tester);
    expect(find.text(t('transactions.read_only')), findsOneWidget);
    expect(byKey('transactions-add'), findsNothing);
    await tapKey(tester, 'transactions-more');
    expect(byKey('many-start'), findsNothing);
    await tapKey(tester, 'open-templates');
    expect(byKey('templates-add'), findsNothing);
  });

  testWidgets('the last list stays for display without a connection, with nothing that is not shown', (tester) async {
    final first = EntriesHarness()
      ..change('e1', {
        'attachments': [fileJson('f1', 'receipt.pdf')],
        'lines': [lineJson('l1', 12050, category: food, note: 'secret note')],
        'tags': [
          {'id': 't1', 'name': 'secret tag'},
        ],
      });
    await first.openList(tester);
    expect(first.kept, contains('غداء مع الفريق'));
    for (final secret in [linkSecret, 'secret note', 'secret tag', 'Sara Adel']) {
      expect(jsonOf(first, 'transactions.01USER'), isNot(contains(secret)));
    }

    // The next start, without a connection.
    first.api.offline = true;
    first.container.invalidate(transactionFeedLoaderProvider);
    await tester.pumpAndSettle();
    expect(find.text(t('home.offline')), findsOneWidget);
  });

  testWidgets('a kept list comes back at a start without a connection, but not after a refusal', (tester) async {
    final h = EntriesHarness();
    h.prefs.values['cache.transactions.01USER.01WSHOME'] = '';
    await h.openList(tester);
    final name = h.prefs.values.keys.firstWhere((key) => key.contains('transactions.01USER.01WSHOME'));
    final kept = h.prefs.values[name]!;
    expect(kept, contains('غداء'));
    h.api.fails(list, 403, 'forbidden');
    h.container.invalidate(transactionFeedLoaderProvider);
    await tester.pumpAndSettle();
    expect(h.prefs.values[name] ?? '', isNot(contains('غداء')));
    expect(byKey('transaction-e1'), findsNothing);
  });

  testWidgets('a failed reload never puts an older list in the place of what was just saved', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    // The transaction is recorded, and then the connection is gone.
    h.api.on('POST /transactions', (request) {
      final answer = h.record(request);
      h.api.offline = true;
      return answer;
    });
    await tapKey(tester, 'transactions-add');
    await fill(tester, 'entry-amount', '15');
    await tapKey(tester, 'entry-save');
    await scrollTo(tester, byKey('transaction-made1'));
    expect(byKey('transaction-made1'), findsOneWidget);
    // Nobody but the API adds up.
    expect(byKey('transactions-totals'), findsNothing);
  });

  testWidgets('another workspace starts anew: no search, no filter and no late answer of the last one', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    await tapKey(tester, 'transactions-filter');
    await tapKey(tester, 'filter-account');
    await tapText(tester, 'نقدية البيت');
    await tapKey(tester, 'filter-apply');
    await scrollTo(tester, byKey('transactions-search'));
    final late = Completer<http.Response>();
    h.api.on(list, (request) {
      return request.headers['X-Workspace-Id'] == '01WSHOME'
          ? late.future
          : FakeApi.jsonResponse(EntriesHarness.pageOf(const []));
    });
    await tester.enterText(find.descendant(of: byKey('transactions-search'), matching: find.byType(TextField)), 'غ');
    await tester.pump(const Duration(milliseconds: 400));
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    late.complete(FakeApi.jsonResponse(EntriesHarness.pageOf([entryJson('e1')])));
    await tester.pumpAndSettle();
    expect(byKey('transaction-e1'), findsNothing);
    final there = h.api.sent(list).where((request) => request.headers['X-Workspace-Id'] == '01WSSHOP');
    expect(there, isNotEmpty);
    for (final request in there) {
      expect(request.url.queryParameters.keys.where((key) => key.startsWith('filter')), isEmpty);
    }
  });

  testWidgets('hidden balances stay hidden in the list', (tester) async {
    final h = EntriesHarness()..hideBalances();
    await h.openList(tester);
    await scrollTo(tester, byKey('transaction-e1'));
    expect(find.textContaining('120.50', findRichText: true), findsNothing);
    expect(find.byType(MoneyText), findsWidgets);
  });
}

String jsonOf(EntriesHarness h, String part) =>
    h.prefs.values.entries.where((kept) => kept.key.contains(part)).map((kept) => kept.value).join('\n');
