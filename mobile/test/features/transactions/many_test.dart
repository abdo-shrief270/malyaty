import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/transactions/domain/transaction.dart' show maxAtOnce;

import '../../support/fakes.dart';
import '../../support/harness.dart';

import 'support.dart';

void main() {
  const bulk = 'POST /transactions/bulk';

  Future<EntriesHarness> choose(
    WidgetTester tester,
    List<String> ids, {
    void Function(EntriesHarness h)? prepare,
  }) async {
    final h = EntriesHarness();
    prepare?.call(h);
    await h.openList(tester);
    await tapKey(tester, 'transactions-more');
    await tapKey(tester, 'many-start');
    for (final id in ids) {
      await tapKey(tester, 'transaction-$id');
    }
    return h;
  }

  testWidgets('chosen rows get a category together, all in one request', (tester) async {
    final h = await choose(tester, ['e1', 'e4']);
    expect(find.text(t('transactions.many.chosen', params: {'count': 2})), findsOneWidget);
    await tapKey(tester, 'many-change');
    await tapKey(tester, 'many-category');
    await tapText(tester, 'البيت');
    expect(h.api.lastBody(bulk), {
      'ids': ['e1', 'e4'],
      'action': 'set_category',
      'category_id': 'home',
    });
    expect(h.keysOf(bulk).single, isNotEmpty);
    expect(find.text(t('transactions.many.done', params: {'count': 2})), findsOneWidget);
    // Nothing is chosen any more.
    expect(byKey('many-change'), findsNothing);
  });

  testWidgets('no category and no contact can be given too, and tags be added', (tester) async {
    final h = await choose(tester, ['e1']);
    await tapKey(tester, 'many-change');
    await tapKey(tester, 'many-contact');
    await tapText(tester, t('contacts.pick_none'));
    expect(h.api.lastBody(bulk), {
      'ids': ['e1'],
      'action': 'set_contact',
      'contact_id': null,
    });
    await waitForMessage(tester);
    await tester.longPress(byKey('transaction-e1'));
    await tester.pumpAndSettle();
    await tapKey(tester, 'many-change');
    await tapKey(tester, 'many-addTags');
    await tapText(tester, 'الساحل');
    await tapKey(tester, 'tag-picker-done');
    expect(h.api.lastBody(bulk), {
      'ids': ['e1'],
      'action': 'add_tags',
      'tag_ids': ['t2'],
    });
  });

  testWidgets('it offers only what one of them allows, and no category for both kinds', (tester) async {
    final h = await choose(tester, ['e1', 'e2']);
    await tapKey(tester, 'many-change');
    expect(find.text(t('transactions.many.one_kind')), findsOneWidget);
    await tapKey(tester, 'many-category');
    expect(h.api.sent(bulk), isEmpty);
    for (final key in ['many-post', 'many-submit', 'many-delete']) {
      expect(byKey(key), findsNothing);
    }
    await tapKey(tester, 'many-cancel');
    await fill(tester, 'cancel-reason', 'مكررة');
    await tapKey(tester, 'cancel-confirm');
    expect(h.api.lastBody(bulk), {
      'ids': ['e1', 'e2'],
      'action': 'void',
      'reason': 'مكررة',
    });
  });

  testWidgets('when some are refused nothing changes, and the reason stands at its row', (tester) async {
    final h = await choose(
      tester,
      ['e1', 'e4'],
      prepare: (h) => h.api.fails(
        bulk,
        422,
        'bulk_refused',
        details: {
          'errors': {
            'e1': {'code': 'transaction_not_a_draft', 'message': 'From the API.'},
            'e4': {'code': 'transaction_in_use', 'message': 'يحتاج إليها مبلغ لك.'},
          },
        },
      ),
    );
    await tapKey(tester, 'many-change');
    await tapKey(tester, 'many-delete');
    expect(h.api.sent(bulk), isEmpty);
    await tapText(tester, t('transactions.delete'));
    expect(find.text(t('transactions.error.many_refused')), findsOneWidget);
    await scrollTo(tester, byKey('transaction-e1'));
    expect(inside('transaction-e1', t('transactions.error.not_a_draft')), findsOneWidget);
    await scrollTo(tester, byKey('transaction-e4'));
    expect(inside('transaction-e4', 'يحتاج إليها مبلغ لك.'), findsOneWidget);
    // They stay chosen, to take the one out that stands in the way.
    expect(find.text(t('transactions.many.chosen', params: {'count': 2})), findsOneWidget);
  });

  testWidgets('a lost answer says it may be done and keeps its key for the same change', (tester) async {
    final h = await choose(tester, ['e4']);
    h.api.on(bulk, (_) => throw http.ClientException('lost'));
    for (var i = 0; i < 2; i++) {
      await tapKey(tester, 'many-change');
      await tapKey(tester, 'many-post');
      await tapText(tester, t('transactions.post'));
    }
    expect(find.text(t('transactions.error.maybe_done')), findsOneWidget);
    expect(h.keysOf(bulk), hasLength(2));
    expect(h.keysOf(bulk).toSet(), hasLength(1));
  });

  testWidgets('after an error of the service the same change is asked anew', (tester) async {
    final h = await choose(tester, ['e4']);
    h.api.fails(bulk, 500, 'server_error');
    for (var i = 0; i < 2; i++) {
      await tapKey(tester, 'many-change');
      await tapKey(tester, 'many-contact');
      await tapText(tester, t('contacts.pick_none'));
    }
    expect(h.keysOf(bulk).toSet(), hasLength(2));
  });

  group('recording several', () {
    Future<EntriesHarness> record(
      WidgetTester tester,
      List<String> ids, {
      required List<String> recorded,
      List<String> gone = const [],
    }) async {
      final h = await choose(tester, ids);
      h.api.on(bulk, (_) {
        for (final id in recorded) {
          h.change(id, {'status': 'posted'});
        }
        h.entries = [...h.entries.where((entry) => !gone.contains(entry['id']))];
        return FakeApi.jsonResponse({'data': <String, dynamic>{}});
      });
      await tapKey(tester, 'many-change');
      await tapKey(tester, 'many-post');
      await tapText(tester, t('transactions.post'));
      return h;
    }

    testWidgets('says how many when all of them are recorded', (tester) async {
      await record(tester, ['e3', 'e4'], recorded: ['e3', 'e4']);
      expect(find.text(t('transactions.many.done', params: {'count': 2})), findsOneWidget);
    });

    testWidgets('does not count one that waits for approval', (tester) async {
      await record(tester, ['e3', 'e4'], recorded: ['e4']);
      expect(find.text(t('transactions.many.done_approval')), findsOneWidget);
      expect(find.text(t('transactions.many.done', params: {'count': 2})), findsNothing);
    });

    testWidgets('promises nothing about one that is not in the list any more', (tester) async {
      await record(tester, ['e3', 'e4'], recorded: ['e3', 'e4'], gone: ['e3']);
      expect(find.text(t('transactions.many.done_approval')), findsOneWidget);
    });
  });

  testWidgets('another filter lets the choice go, and says so', (tester) async {
    await choose(tester, ['e1']);
    await tapKey(tester, 'only-expense');
    expect(find.text(t('transactions.many.let_go')), findsOneWidget);
    expect(find.text(t('transactions.many.chosen', params: {'count': 0})), findsOneWidget);
  });

  testWidgets('all that are shown can be chosen, up to what the API takes', (tester) async {
    await choose(
      tester,
      [],
      prepare: (h) => h
        ..pageSize = maxAtOnce + 5
        ..entries = [for (var i = 0; i < maxAtOnce + 3; i++) entryJson('n$i')],
    );
    await tapKey(tester, 'many-all');
    expect(find.text(t('transactions.many.chosen', params: {'count': maxAtOnce})), findsOneWidget);
    expect(find.text(t('transactions.many.limit', params: {'count': maxAtOnce})), findsOneWidget);
  });

  testWidgets('the back button stops choosing before it leaves', (tester) async {
    await choose(tester, ['e1']);
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(byKey('many-change'), findsNothing);
    expect(byKey('transactions-add'), findsOneWidget);
  });
}
