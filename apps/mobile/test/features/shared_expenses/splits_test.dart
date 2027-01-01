import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/shared_expenses/shared_expenses_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';

import '../people_ledger/support.dart';

void main() {
  Future<PeopleHarness> list(WidgetTester tester, {PeopleHarness? app}) async {
    final it = app ?? PeopleHarness();
    await it.pump(tester, small: true);
    await tapKey(tester, 'nav-shared_expenses');
    return it;
  }

  Future<PeopleHarness> open(WidgetTester tester, String id, {PeopleHarness? app}) async {
    final it = app ?? PeopleHarness();
    await it.start(tester, (context) => openSplit(context, id));
    return it;
  }

  group('the list', () {
    testWidgets('what, with whom and how much still comes back', (tester) async {
      await list(tester, app: PeopleHarness(language: 'en'));
      await scrollTo(tester, byKey('split-s1'));
      expect(words('split-s1'), contains('with ${names['mona']}, ${names['nour']}'));
      expect(words('split-s1'), contains('900'));
      await scrollTo(tester, byKey('split-s2'));
      expect(inside('split-s2', t('splits.settled', language: 'en')), findsOneWidget);
      await tapKey(tester, 'splits-open');
      expect(byKey('split-s2'), findsNothing);
      await scrollTo(tester, byKey('splits-settled'));
      await tester.tap(byKey('splits-settled'));
      await tester.pumpAndSettle();
      expect(byKey('split-s1'), findsNothing);
      expect(byKey('split-s2'), findsOneWidget);
    });

    testWidgets('more people than fit are counted', (tester) async {
      names['ali'] = 'علي';
      addTearDown(() => names.remove('ali'));
      final app = PeopleHarness(language: 'en');
      app.putSplit(splitJson('s1', parts: [for (final who in names.keys) part(who, 100)]));
      await list(tester, app: app);
      await scrollTo(tester, byKey('split-s1'));
      expect(words('split-s1'), contains('1 more'));
      expect(words('split-s1'), isNot(contains('علي')));
    });

    testWidgets('nothing yet, for whoever may split and whoever only looks', (tester) async {
      await list(tester, app: PeopleHarness()..splits = []);
      expect(find.text(t('splits.empty.add')), findsOneWidget);
      await leave(tester);
      await list(tester, app: PeopleHarness(permissions: lookingRights)..splits = []);
      expect(find.text(t('splits.empty.all')), findsOneWidget);
      expect(byKey('splits-add'), findsNothing);
    });

    testWidgets('an API that fails says so and is asked again', (tester) async {
      final app = PeopleHarness();
      app.api.fails('GET /shared-expenses', 500, 'server_error');
      await list(tester, app: app);
      expect(byKey('split-s1'), findsNothing);
      app.api.json('GET /shared-expenses', {
        'data': app.splits,
        'meta': {'next_cursor': null},
      });
      await tester.tap(find.byType(AppButton).first);
      await tester.pumpAndSettle();
      expect(byKey('split-s1'), findsOneWidget);
    });

    testWidgets('a right is missing: nothing is asked for', (tester) async {
      final app = PeopleHarness(permissions: [...peopleRights.where((it) => it != 'dues.view')]);
      await list(tester, app: app);
      expect(app.api.sent('GET /shared-expenses'), isEmpty);
    });

    testWidgets('without the loans and the categories it works as well', (tester) async {
      final app = PeopleHarness(
        permissions: [...peopleRights.where((it) => !it.startsWith('people_ledger.') && !it.startsWith('categories.'))],
      );
      await list(tester, app: app);
      expect(byKey('split-s1'), findsOneWidget);
      await tapKey(tester, 'splits-add');
      expect(byKey('split-category'), findsNothing);
      expect(byKey('from-account'), findsOneWidget);
    });

    testWidgets('without a connection the last answer is shown', (tester) async {
      final first = await list(tester);
      await leave(tester);
      final again = PeopleHarness();
      again.prefs.values.addAll(first.prefs.values);
      again.secure.values.addAll(first.secure.values);
      again.api.offline = true;
      await list(tester, app: again);
      expect(byKey('split-s1'), findsOneWidget);
      expect(find.byType(OfflineNotice), findsWidgets);
    });

    testWidgets('it follows a payment and a transaction that changed elsewhere', (tester) async {
      final app = await list(tester);
      app.putSplit(splitJson('s1', title: 'اسم آخر'));
      app.container.read(contactsChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(inside('split-s1', 'اسم آخر'), findsOneWidget);
      app.splits = [];
      app.container.read(transactionChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(byKey('split-s1'), findsNothing);
    });

    testWidgets('a late answer of the last workspace says nothing in the next', (tester) async {
      final app = await list(tester);
      final answer = Completer<http.Response>();
      final late = {
        'data': app.splits,
        'meta': {'next_cursor': null},
      };
      app.api.on(
        'GET /shared-expenses',
        (r) => PeopleHarness.isHome(r)
            ? answer.future
            : FakeApi.jsonResponse({
                'data': <Object>[],
                'meta': {'next_cursor': null},
              }),
      );
      app.container.read(contactsChangesProvider.notifier).reload();
      await tester.pump();
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      await tapKey(tester, 'nav-shared_expenses');
      answer.complete(FakeApi.jsonResponse(late));
      await tester.pumpAndSettle();
      expect(byKey('split-s1'), findsNothing);
    });
  });

  group('one of them', () {
    testWidgets('each part, what is left, and where it was paid', (tester) async {
      await open(
        tester,
        's1',
        app: PeopleHarness(language: 'en')
          ..putSplit(
            splitJson(
              's1',
              parts: [
                part(null, 45000),
                part('mona', 45000, settled: 20000, waiting: 25000),
                part('nour', 45000, overdue: true),
              ],
              on: '2026-12-21',
              group: 'Trip',
            ),
          ),
      );
      expect(inside('split-open', '700'), findsOneWidget);
      await scrollTo(tester, byKey('share-mona'));
      expect(words('share-mona'), contains('EGP 250 left of EGP 450'));
      expect(words('share-mona'), contains('EGP 250 waiting'));
      // All that is left of it waits already.
      expect(byKey('share-pay-mona'), findsNothing);
      await scrollTo(tester, byKey('share-nour'));
      expect(inside('share-nour', t('splits.late', language: 'en')), findsOneWidget);
      expect(byKey('share-pay-nour'), findsOneWidget);
      expect(byKey('share-pay-me'), findsNothing);
      await scrollTo(tester, byKey('split-why-not'));
      expect(byKey('split-remove'), findsNothing);
      await tapKey(tester, 'split-transaction');
      expect(find.text(t('transactions.one', language: 'en')), findsOneWidget);
    });

    testWidgets('paid back goes through the payment screen, and it is seen here', (tester) async {
      final app = await open(tester, 's1');
      await tapKey(tester, 'share-pay-mona');
      expect(byKey('payment-save'), findsOneWidget);
      await tapKey(tester, 'payment-save');
      expect(app.api.lastBody('POST /dues/s1-mona/settle')['amount'], money(45000));
      await scrollTo(tester, byKey('share-mona'));
      expect(inside('share-mona', t('splits.settled')), findsOneWidget);
      expect(byKey('share-pay-mona'), findsNothing);
      await scrollTo(tester, byKey('split-open'));
      expect(inside('split-open', '450'), findsOneWidget);
    });

    testWidgets('taken away: the expense stays, unless somebody wants it gone too', (tester) async {
      for (final both in [false, true]) {
        final app = await list(tester);
        await tapKey(tester, 'split-s1');
        await tapKey(tester, 'split-remove');
        if (both) await tapKey(tester, 'remove-both');
        await tapKey(tester, 'remove-confirm');
        final sent = app.api.sent('DELETE /shared-expenses/s1').single;
        expect(sent.url.queryParameters, both ? {'cancel_transaction': 'true'} : isEmpty);
        expect(find.text(t(both ? 'splits.remove.done_both' : 'splits.remove.done')), findsOneWidget);
        // Back in the list, where it is gone.
        expect(byKey('split-remove'), findsNothing);
        expect(byKey('split-s1'), findsNothing);
        await leave(tester);
      }
    });

    testWidgets('closing the question changes nothing', (tester) async {
      final app = await open(tester, 's1');
      await tapKey(tester, 'split-remove');
      await tapText(tester, t('dues.cancel_no'));
      expect(app.api.sent('DELETE /shared-expenses/s1'), isEmpty);
      expect(byKey('split-remove'), findsOneWidget);
    });

    testWidgets('a lost answer to taking it away is found out', (tester) async {
      final app = await open(tester, 's1');
      app.losesAnswer('DELETE /shared-expenses/s1', (_) {
        app.splits = [];
        return http.Response('', 204);
      });
      await tapKey(tester, 'split-remove');
      await tapKey(tester, 'remove-both');
      await tapKey(tester, 'remove-confirm');
      expect(find.text(t('splits.remove.done_both')), findsOneWidget);
      expect(byKey('split-remove'), findsNothing);
    });

    testWidgets('one that never got there says that nobody knows', (tester) async {
      final app = await open(tester, 's1');
      app.losesAnswer('DELETE /shared-expenses/s1', (_) => http.Response('', 204));
      await tapKey(tester, 'split-remove');
      await tapKey(tester, 'remove-confirm');
      expect(inside('form-error', t('contacts.error.maybe_done')), findsOneWidget);
      expect(byKey('split-remove'), findsOneWidget);
    });

    testWidgets('somebody paid meanwhile: it says why it stays', (tester) async {
      final app = await open(tester, 's1');
      app.api.fails('DELETE /shared-expenses/s1', 409, 'due_has_payments', details: {'contact_id': 'mona'});
      await tapKey(tester, 'split-remove');
      await tapKey(tester, 'remove-confirm');
      expect(inside('form-error', t('splits.remove.not')), findsOneWidget);
    });

    testWidgets('whoever only looks sees no button', (tester) async {
      await open(tester, 's1', app: PeopleHarness(permissions: lookingRights));
      for (final key in ['share-pay-mona', 'split-edit', 'split-remove', 'split-why-not']) {
        expect(byKey(key), findsNothing, reason: key);
      }
    });

    testWidgets('taken away from another page of it: the page underneath and the way there say so', (tester) async {
      final app = PeopleHarness();
      app.api.json('GET /dues/s1-mona', {'data': app.dues.firstWhere((due) => due['id'] == 's1-mona')});
      await app.start(tester, (context) => openSplit(context, 's1'));
      await tapKey(tester, 'share-mona');
      await tapText(tester, t('splits.open'));
      await tapKey(tester, 'split-remove');
      await tapKey(tester, 'remove-confirm');
      expect(find.text(t('splits.remove.done')), findsOneWidget);
      await tapText(tester, t('splits.open'));
      expect(find.text(t('splits.gone')), findsOneWidget);
      await goBack(tester);
      await goBack(tester);
      expect(find.text(t('splits.gone')), findsOneWidget);
      expect(byKey('split-remove'), findsNothing);
      expect(
        app.api.sent('GET /shared-expenses/s1').length,
        lessThan(6),
        reason: 'it is not asked for again and again',
      );
    });

    testWidgets('one that is gone says so', (tester) async {
      await open(tester, 's1', app: PeopleHarness()..splits = []);
      expect(find.text(t('splits.gone')), findsOneWidget);
    });
  });

  group('the way there', () {
    testWidgets('from what somebody owes', (tester) async {
      final app = PeopleHarness();
      app.api.json('GET /dues/s1-mona', {'data': app.dues.firstWhere((due) => due['id'] == 's1-mona')});
      await app.start(tester, (context) => openDue(context, 's1-mona'));
      await tapText(tester, t('splits.open'));
      expect(app.api.sent('GET /shared-expenses/s1'), isNotEmpty);
    });

    testWidgets('from the expense, which is not split twice', (tester) async {
      final app = PeopleHarness();
      app.change('e1', {
        'in_use_by': {'module': 'shared_expenses', 'message': 'مقسوم مع غيرك.'},
      });
      await app.start(tester, (context) => openTransaction(context, 'e1'));
      expect(byKey('entry-share'), findsNothing);
      await tapKey(tester, 'entry-holder');
      expect(app.api.sent('GET /shared-expenses').single.url.queryParameters['filter[transaction_id]'], 'e1');
      expect(byKey('split-open'), findsOneWidget);
    });
  });
}
