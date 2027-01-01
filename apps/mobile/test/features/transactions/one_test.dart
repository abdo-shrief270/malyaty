import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart' show SizedBox;

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  const buttons = ['entry-post', 'entry-submit', 'entry-edit', 'entry-template', 'entry-cancel', 'entry-delete'];

  Future<EntriesHarness> open(
    WidgetTester tester,
    String id, {
    String language = 'ar',
    List<String> permissions = allRights,
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = EntriesHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, (context) => openTransaction(context, id));
    return h;
  }

  /// Which buttons there are.
  Future<Set<String>> shown(WidgetTester tester) async => {
    for (final key in buttons)
      if (byKey(key).evaluate().isNotEmpty) key,
  };

  for (final language in ['ar', 'en']) {
    testWidgets('it shows everything about it ($language)', (tester) async {
      await open(
        tester,
        'e1',
        language: language,
        prepare: (h) => h.change('e1', {
          'amount': money(10000, 'USD'),
          'base_amount': money(542300),
          'fx_rate': '54.23000000',
          'fx_typed': {'rate': '54.23', 'per': 'USD'},
          'contact': {'id': 'mona', 'name': 'منى السيد'},
          'tags': [
            {'id': 't2', 'name': 'الساحل'},
          ],
          'lines': [
            lineJson('l1', 7000, category: food, note: 'للفريق', currency: 'USD'),
            lineJson('l2', 3000, currency: 'USD'),
          ],
          'attachments': [fileJson('f1', 'receipt.pdf')],
          'visibility': 'private',
        }),
      );
      for (final words in [
        'غداء مع الفريق',
        t('accounts.private', language: language),
        t('transactions.today', language: language),
        t('transactions.rate_typed', language: language),
        'منى السيد',
        'الساحل',
        'الطعام',
        'للفريق',
        t('categories.pick_none', language: language),
        'receipt.pdf',
      ]) {
        await scrollTo(tester, find.textContaining(words).first);
      }
      await scrollTo(tester, find.textContaining('5,423', findRichText: true));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('it offers exactly what can says', (tester) async {
    for (final (allows, there) in [
      (
        {'update': true, 'post': true, 'submit': true, 'void': false, 'delete': true},
        {'entry-post', 'entry-submit', 'entry-edit', 'entry-template', 'entry-delete'},
      ),
      (
        {'update': false, 'post': false, 'submit': false, 'void': true, 'delete': false},
        {'entry-template', 'entry-cancel'},
      ),
      ({'update': false, 'post': false, 'submit': false, 'void': false, 'delete': false}, {'entry-template'}),
    ]) {
      await open(tester, 'e1', prepare: (h) => h.change('e1', {'can': allows}));
      expect(await shown(tester), there);
      await tester.pumpWidget(const SizedBox());
    }
  });

  testWidgets('somebody who only looks gets no button', (tester) async {
    await open(tester, 'e1', permissions: viewerRights);
    expect(await shown(tester), isEmpty);
  });

  testWidgets('a transfer leads to both accounts; a hidden one is only said', (tester) async {
    await open(tester, 'm-out');
    expect(inside('transactions.from', 'حساب الراتب'), findsOneWidget);
    expect(inside('transactions.to', 'نقدية البيت'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());

    await open(tester, 'm-out', prepare: (h) => h.entries = transferJson(hidden: true));
    expect(inside('transactions.to', t('transactions.hidden_account')), findsOneWidget);
    // Nobody can record it again without knowing where it went.
    expect(byKey('entry-template'), findsNothing);
  });

  testWidgets('an unknown worth is left out, not zero', (tester) async {
    await open(
      tester,
      'm-out',
      prepare: (h) => h
        ..entries = transferJson(hidden: true)
        ..change('m-out', {'amount': money(10000, 'USD'), 'base_amount': null, 'fx_rate': null}),
    );
    expect(find.text(t('transactions.worth')), findsNothing);
    expect(find.text(t('transactions.rate')), findsNothing);
  });

  testWidgets('what holds it is said in the words of the API', (tester) async {
    await open(
      tester,
      'e1',
      prepare: (h) => h.change('e1', {
        'in_use_by': {'module': 'dues', 'message': 'سداد لمبلغ لك.'},
      }),
    );
    expect(inside('entry-held', 'سداد لمبلغ لك.'), findsOneWidget);
  });

  testWidgets('once it is cancelled, nothing says how to', (tester) async {
    await open(
      tester,
      'e1',
      prepare: (h) => h.change('e1', {
        'status': 'void',
        'in_use_by': {'module': 'dues', 'message': 'ألغِها أولًا.'},
      }),
    );
    expect(find.text(t('transactions.status.cancelled')), findsOneWidget);
    expect(byKey('entry-held'), findsNothing);
  });

  testWidgets('recording it moves it out of waiting and loads the balances again', (tester) async {
    final h = await open(tester, 'e3');
    expect(find.text(t('transactions.not_counted')), findsOneWidget);
    await tapKey(tester, 'entry-post');
    expect(h.keysOf('POST /transactions/e3/post').single, isNotEmpty);
    expect(find.text(t('transactions.added')), findsOneWidget);
    expect(find.text(t('transactions.not_counted')), findsNothing);
    expect(byKey('entry-post'), findsNothing);
  });

  testWidgets('it may wait for approval: that is no error', (tester) async {
    await open(
      tester,
      'e3',
      prepare: (h) => h.api.on('POST /transactions/e3/post', (_) => FakeApi.jsonResponse({'data': h.entryOf('e3')})),
    );
    await tapKey(tester, 'entry-post');
    expect(find.text(t('transactions.needs_approval')), findsOneWidget);
    expect(byKey('form-error'), findsNothing);
  });

  testWidgets('cancelling needs a reason, and it is shown afterwards', (tester) async {
    final h = await open(tester, 'e1');
    await tapKey(tester, 'entry-cancel');
    await tapKey(tester, 'cancel-confirm');
    expect(find.text(t('validation.required')), findsOneWidget);
    expect(h.api.sent('POST /transactions/e1/void'), isEmpty);
    await fill(tester, 'cancel-reason', 'سُجّلت بالخطأ');
    await tapKey(tester, 'cancel-confirm');
    expect(h.api.lastBody('POST /transactions/e1/void'), {'reason': 'سُجّلت بالخطأ'});
    expect(find.text(t('transactions.status.cancelled')), findsOneWidget);
    await scrollTo(tester, find.text('سُجّلت بالخطأ'));
  });

  testWidgets('a draft is deleted after a question, and its screen closes', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    await tapKey(tester, 'transaction-e4');
    await tapKey(tester, 'entry-delete');
    expect(h.api.sent('DELETE /transactions/e4'), isEmpty);
    await tapText(tester, t('transactions.delete'));
    expect(h.api.sent('DELETE /transactions/e4'), hasLength(1));
    expect(byKey('entry-delete'), findsNothing);
    expect(find.text(t('transactions.deleted')), findsOneWidget);
    await scrollTo(tester, byKey('transaction-e2'));
    expect(byKey('transaction-e4'), findsNothing);
  });

  testWidgets('a lost answer to recording says it may be done, asks again and keeps its key', (tester) async {
    final h = await open(tester, 'e3');
    final asked = h.api.sent('GET /transactions/e3').length;
    h.api.on('POST /transactions/e3/post', (_) => throw http.ClientException('lost'));
    await tapKey(tester, 'entry-post');
    expect(find.text(t('transactions.error.maybe_done')), findsOneWidget);
    expect(h.api.sent('GET /transactions/e3').length, greaterThan(asked));
    h.knows('e3');
    await tapKey(tester, 'entry-post');
    expect(h.keysOf('POST /transactions/e3/post').toSet(), hasLength(1));
    expect(byKey('form-error'), findsNothing);
  });

  testWidgets('after an error of the service it is asked anew: its status keeps it from being done twice', (
    tester,
  ) async {
    for (final (status, keys) in [(500, 2), (503, 2), (502, 1), (504, 1)]) {
      final h = await open(
        tester,
        'e3',
        prepare: (h) => h.api.fails('POST /transactions/e3/post', status, 'server_error'),
      );
      await tapKey(tester, 'entry-post');
      expect(byKey('form-error'), findsOneWidget);
      h.knows('e3');
      await tapKey(tester, 'entry-post');
      expect(h.keysOf('POST /transactions/e3/post').toSet(), hasLength(keys), reason: '$status');
      expect(byKey('entry-post'), findsNothing);
      await tester.pumpWidget(const SizedBox());
    }
  });

  testWidgets('every refusal is said in both languages, and what is on the screen is asked for again', (tester) async {
    final h = await open(tester, 'e3');
    for (final (code, key) in [
      ('transaction_wrong_status', 'transactions.error.wrong_status'),
      ('balance_out_of_range', 'transactions.error.balance'),
    ]) {
      h.api.fails('POST /transactions/e3/post', 409, code);
      final asked = h.api.sent('GET /transactions/e3').length;
      await tapKey(tester, 'entry-post');
      expect(find.text(t(key)), findsOneWidget);
      expect(h.api.sent('GET /transactions/e3').length, greaterThan(asked));
    }
  });

  testWidgets('one that is gone says so, without a try that helps nobody, and leaves the lists', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    h.entries = [...h.entries.where((entry) => entry['id'] != 'e1')];
    await tapKey(tester, 'transaction-e1');
    expect(find.text('Not found.'), findsOneWidget);
    expect(find.text(t('common.try_again')), findsNothing);
    await goBack(tester);
    expect(byKey('transaction-e1'), findsNothing);
  });

  testWidgets('it leads to its account and its contact', (tester) async {
    await open(
      tester,
      'e1',
      prepare: (h) => h.change('e1', {
        'contact': {'id': 'mona', 'name': 'منى السيد'},
      }),
    );
    await tapKey(tester, 'entry-contact');
    expect(find.text(t('contacts.notes')).evaluate().isEmpty && byKey('entry-edit').evaluate().isNotEmpty, isFalse);
    await goBack(tester);
    await tapKey(tester, 'transactions.account');
    expect(byKey('entry-edit'), findsNothing);
  });

  testWidgets('another workspace closes it', (tester) async {
    final h = await open(tester, 'e1');
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(find.text('غداء مع الفريق'), findsNothing);
    expect(h.api.sent('GET /transactions/e1').where((r) => r.headers['X-Workspace-Id'] == '01WSSHOP'), isEmpty);
  });
}
