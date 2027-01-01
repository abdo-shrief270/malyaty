import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/people_ledger/people_ledger_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';

import 'support.dart';

void main() {
  Future<PeopleHarness> open(WidgetTester tester, {PeopleHarness? app}) async {
    final it = app ?? PeopleHarness();
    await it.pump(tester, small: true);
    await tapKey(tester, 'nav-people');
    return it;
  }

  Finder owes(String id) => byKey('person-$id-receivable');
  Finder owed(String id) => byKey('person-$id-payable');

  group('who owes whom', () {
    testWidgets('both ways, each with the story and the day, and the totals of the API', (tester) async {
      await open(tester, app: PeopleHarness(language: 'en'));
      // 2,000 lent and 450 of each of two parts; 600 left of 900 borrowed.
      expect(inside('people-total-receivable', '2,900'), findsOneWidget);
      expect(inside('people-total-payable', '600'), findsOneWidget);
      await scrollTo(tester, owes('mona'));
      expect(inside('person-mona-receivable', '2,450'), findsOneWidget);
      expect(words('person-mona-receivable'), contains('You lent 2,000'));
      expect(inside('person-mona-receivable', 'late since Dec 15, 2026'), findsOneWidget);
      // Whoever owes and is owed stands in both.
      await scrollTo(tester, owes('nour'));
      await scrollTo(tester, owed('nour'));
      expect(inside('person-nour-payable', '600'), findsOneWidget);
      expect(words('person-nour-payable'), contains('You borrowed 900, paid back 300'));
      // Nobody who owes nothing any more.
      expect(owes('omar'), findsNothing);
      await scrollTo(tester, byKey('people-not-counted'));
    });

    testWidgets('a person leads to everything between the two of you', (tester) async {
      final app = await open(tester);
      await tester.tap(owes('mona'));
      await tester.pumpAndSettle();
      expect(app.api.sent('GET /contacts/mona'), isNotEmpty);
      // The loan and the part, each with its way to be paid back.
      await scrollTo(tester, byKey('due-l1'));
      await scrollTo(tester, byKey('due-s1-mona'));
    });

    testWidgets('nobody yet: what it is for', (tester) async {
      final app = PeopleHarness()
        ..loans = []
        ..splits = [];
      await open(tester, app: app);
      expect(find.text(t('people.empty.add')), findsOneWidget);
    });

    testWidgets('only people who owe you: the other side says so', (tester) async {
      final app = PeopleHarness();
      app.loans = [app.loans.first];
      await open(tester, app: app);
      await scrollTo(tester, find.text(t('people.none.payable')));
    });

    testWidgets('no rate for what somebody owes: there is no total, and no zero', (tester) async {
      final app = PeopleHarness(language: 'en')..splits = [];
      app.loans = [
        loanJson('l1', currency: 'USD', amount: 10000),
        loanJson('l2', contact: 'nour', direction: 'borrowed'),
      ];
      app.api.on('GET /people-balances', (r) {
        final answer = app.balances();
        ((answer['meta'] as Body)['totals'] as Body)
          ..['receivable'] = {'amount': money(0), 'remaining': money(0)}
          ..['unconverted_currencies'] = ['USD'];
        return FakeApi.jsonResponse(answer);
      });
      await open(tester, app: app);
      expect(words('people-total-receivable'), contains('no exchange rate'));
      expect(inside('people-total-receivable', '0'), findsNothing);
      expect(inside('people-total-payable', '2,000'), findsOneWidget);
    });

    testWidgets('an API that fails says so and is asked again', (tester) async {
      final app = PeopleHarness();
      app.api.fails('GET /people-balances', 500, 'server_error');
      await open(tester, app: app);
      expect(find.text(t('people.empty.add')), findsNothing);
      app.api.on('GET /people-balances', (_) => FakeApi.jsonResponse(app.balances()));
      await tester.tap(find.byType(AppButton).first);
      await tester.pumpAndSettle();
      expect(byKey('people-total-receivable'), findsOneWidget);
    });

    testWidgets('without a connection the last answer is shown, and says so', (tester) async {
      final first = await open(tester);
      await leave(tester);
      final again = PeopleHarness();
      again.prefs.values.addAll(first.prefs.values);
      again.secure.values.addAll(first.secure.values);
      again.api.offline = true;
      await open(tester, app: again);
      expect(inside('people-total-receivable', '2,900'), findsOneWidget);
      expect(find.byType(OfflineNotice), findsWidgets);
    });

    testWidgets('after a refusal the last answer is not shown any more', (tester) async {
      final app = await open(tester);
      app.api.fails('GET /people-balances', 403, 'forbidden');
      app.container.read(contactsChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(byKey('people-total-receivable'), findsNothing);
      app.api.offline = true;
      app.container.read(contactsChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(byKey('people-total-receivable'), findsNothing);
    });

    testWidgets('it follows a payment, a transaction and a loan made anywhere', (tester) async {
      final app = await open(tester);
      int asked() => app.api.sent('GET /people-balances').length;
      for (final change in [
        () => app.container.read(contactsChangesProvider.notifier).reload(),
        () => app.container.read(transactionChangesProvider.notifier).reload(),
      ]) {
        final before = asked();
        change();
        await tester.pumpAndSettle();
        expect(asked(), greaterThan(before));
      }
    });

    testWidgets('a late answer of the last workspace says nothing in the next', (tester) async {
      final app = await open(tester);
      final answer = Completer<http.Response>();
      final late = app.balances();
      app.api.on(
        'GET /people-balances',
        (r) => PeopleHarness.isHome(r) ? answer.future : FakeApi.jsonResponse(PeopleHarness.empty()),
      );
      app.container.read(contactsChangesProvider.notifier).reload();
      await tester.pump();
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      await tapKey(tester, 'nav-people');
      answer.complete(FakeApi.jsonResponse(late));
      await tester.pumpAndSettle();
      expect(owes('mona'), findsNothing);
      expect(find.text(t('people.empty.add')), findsOneWidget);
    });
  });

  group('what somebody may do', () {
    testWidgets('whoever only looks sees everything and no button', (tester) async {
      await open(tester, app: PeopleHarness(permissions: lookingRights));
      expect(byKey('people-total-receivable'), findsOneWidget);
      expect(byKey('people-lend'), findsNothing);
      expect(byKey('people-split'), findsNothing);
    });

    testWidgets('without the shared costs there is no way to split', (tester) async {
      await open(
        tester,
        app: PeopleHarness(permissions: [...peopleRights.where((it) => !it.startsWith('shared_expenses.'))]),
      );
      expect(byKey('people-lend'), findsOneWidget);
      expect(byKey('people-split'), findsNothing);
    });

    testWidgets('without the dues nothing is asked for', (tester) async {
      final app = PeopleHarness(permissions: [...peopleRights.where((it) => !it.startsWith('dues.'))]);
      await open(tester, app: app);
      expect(app.api.sent('GET /people-balances'), isEmpty);
      expect(byKey('people-lend'), findsNothing);
    });

    testWidgets('without the contacts a person leads nowhere', (tester) async {
      final app = PeopleHarness(permissions: [...peopleRights.where((it) => !it.startsWith('contacts.'))]);
      await open(tester, app: app);
      await tester.tap(owes('mona'));
      await tester.pumpAndSettle();
      expect(app.api.sent('GET /contacts/mona'), isEmpty);
      expect(byKey('people-lend'), findsNothing, reason: 'nobody could be chosen');
    });
  });

  group('on the home page', () {
    Future<PeopleHarness> home(WidgetTester tester, PeopleHarness app) async {
      app.withWidget = true;
      await app.pump(tester, small: true);
      return app;
    }

    for (final language in ['ar', 'en']) {
      testWidgets('the people with the most open, and the way to all of them ($language)', (tester) async {
        await home(tester, PeopleHarness(language: language));
        await scrollTo(tester, byKey('owes-mona-receivable'));
        expect(inside('owes-mona-receivable', t('balance.receivable', language: language)), findsOneWidget);
        await scrollTo(tester, byKey('owes-nour-payable'));
        expect(inside('owes-nour-payable', t('balance.payable', language: language)), findsOneWidget);
        await tapText(tester, t('transactions.recent_all', language: language));
        expect(byKey('people-totals'), findsOneWidget);
      });
    }

    testWidgets('nobody: a button for whoever may lend', (tester) async {
      await home(
        tester,
        PeopleHarness()
          ..loans = []
          ..splits = [],
      );
      await scrollTo(tester, find.text(t('people.empty.all')));
      await tapText(tester, t('people.lend.open'));
      expect(byKey('loan-save'), findsOneWidget);
    });

    testWidgets('without the dues it says why it is empty, and nothing else', (tester) async {
      await home(tester, PeopleHarness(permissions: [...lookingRights.where((it) => it != 'dues.view')]));
      await scrollTo(tester, byKey('people-unseen'));
    });

    testWidgets('it follows what is recorded', (tester) async {
      final app = await home(tester, PeopleHarness());
      await scrollTo(tester, byKey('owes-mona-receivable'));
      app.loans = [];
      app.container.read(contactsChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      expect(inside('owes-mona-receivable', '450'), findsOneWidget);
    });

    testWidgets('both quick actions open their form', (tester) async {
      await home(tester, PeopleHarness());
      await tapText(tester, t('people.lend.open'));
      expect(byKey('loan-save'), findsOneWidget);
      await goBack(tester);
      await tapText(tester, t('splits.add'));
      expect(byKey('split-save'), findsOneWidget);
    });
  });

  testWidgets('whoever may not see it is told so, also when another feature opens it', (tester) async {
    final app = PeopleHarness(permissions: const ['transactions.view']);
    await app.start(tester, openPeople);
    expect(app.api.sent('GET /people-balances'), isEmpty);
    expect(byKey('people-totals'), findsNothing);
  });
}
