import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart' show Account, AccountScreen;
import 'package:malyaty/features/accounts/presentation/account_form_screen.dart' show AccountFormScreen;
import 'package:malyaty/features/credit_cards/credit_cards_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// The list, the home widget, and the way from an account.
void main() {
  List<Map<String, dynamic>> several() => [
    cardJson('visa', 'بطاقة المشتريات'),
    cardJson('gold', 'البطاقة الذهبية', toPay: null, private: true),
    cardJson('plain', 'بطاقة جديدة', plain: true),
  ];

  for (final language in ['ar', 'en']) {
    testWidgets('several cards are a list, each with what is to pay ($language)', (tester) async {
      final h = CardHarness(language: language)..cards = several();
      await h.pump(tester, small: true);
      await tapKey(tester, 'nav-cards');
      await scrollTo(tester, byKey('card-visa'));
      expect(inside('card-visa', '6,900'), findsOneWidget);
      await scrollTo(tester, byKey('card-gold'));
      expect(inside('card-gold', '23,600'), findsOneWidget);
      expect(inside('card-gold', h.s('cards.limit.used')), findsOneWidget);
      await scrollTo(tester, byKey('card-plain'));
      expect(inside('card-plain', h.s('cards.list.no_settings')), findsOneWidget);
      await tapKey(tester, 'card-visa');
      expect(byKey('card-due'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the only card opens at once', (tester) async {
    final h = CardHarness();
    await h.start(tester, openCards);
    expect(byKey('card-due'), findsOneWidget);
    expect(h.api.sent('GET /cards'), hasLength(1));
  });

  testWidgets('without a card it says how to get one, as far as the member may', (tester) async {
    final h = CardHarness()..cards = [];
    await h.start(tester, openCards);
    expect(find.text(t('cards.empty')), findsOneWidget);
    await tapText(tester, t('accounts.add'));
    expect(find.text(t('accounts.add')), findsWidgets);
    // The first card is there when the form closes.
    final form = tester.element(find.byType(AccountFormScreen));
    h.cards = [cardJson('visa', 'بطاقة')];
    Navigator.of(form).pop(Account.fromJson(accountJson('visa', 'بطاقة', type: 'credit_card')));
    await tester.pumpAndSettle();
    expect(find.text(t('cards.empty')), findsNothing);
    expect(byKey('card-settings'), findsOneWidget);
  });

  testWidgets('a viewer is told whom to ask', (tester) async {
    final h = CardHarness(permissions: cardViewerRights)..cards = [];
    await h.start(tester, openCards);
    expect(find.text(t('cards.empty_ask')), findsOneWidget);
    expect(find.text(t('accounts.add')), findsNothing);
  });

  testWidgets('offline nobody is told that there is no card', (tester) async {
    final before = CardHarness()..cards = [];
    await before.start(tester, openCards);
    await tester.pumpWidget(const SizedBox());
    final h = CardHarness();
    h.prefs.values.addAll(before.prefs.values);
    h.api.fails('GET /cards', 503, 'unavailable');
    await h.start(tester, openCards);
    expect(find.text(t('cards.empty')), findsNothing);
    expect(find.text(t('home.offline')), findsOneWidget);
    h.api.json('GET /cards', {'data': h.cards});
    await tapText(tester, t('common.try_again'));
    expect(byKey('card-due'), findsOneWidget);
  });

  testWidgets('nothing of a card is in another workspace', (tester) async {
    final h = CardHarness();
    await h.pump(tester, small: true);
    await tapKey(tester, 'nav-cards');
    expect(byKey('card-due'), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('card-due'), findsNothing);
  });

  group('the home page', () {
    testWidgets('names the cards that wait to be paid, and leads to them', (tester) async {
      final h = CardHarness()
        ..cards = [
          for (final id in ['visa', 'gold', 'plain', 'old', 'x']) cardJson(id, 'بطاقة $id'),
        ];
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('due-plain'));
      expect(byKey('due-old'), findsNothing);
      await scrollTo(tester, byKey('cards-due-more'));
      expect(inside('cards-due-more', '2'), findsOneWidget);
      await tapKey(tester, 'due-visa');
      expect(byKey('card-due'), findsOneWidget);
      await goBack(tester);
      await tapText(tester, t('cards.title'));
      expect(byKey('cards'), findsOneWidget);
    });

    testWidgets('says when none waits, and follows what was paid', (tester) async {
      final h = CardHarness();
      await h.pump(tester, small: true);
      expect(byKey('due-visa'), findsOneWidget);
      h.cards = [cardJson('visa', 'بطاقة', toPay: null)];
      h.reloadScheduled();
      await tester.pumpAndSettle();
      expect(find.text(t('cards.widget.empty')), findsOneWidget);
    });

    testWidgets('fails and comes again, and shows nothing where the API has nothing for it', (tester) async {
      final h = CardHarness();
      h.api.fails('GET /dashboard', 500, 'server_error');
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('cards-due'));
      h.api.json('GET /dashboard', {
        'widgets': [
          {'key': 'card_due', 'data': null},
        ],
      });
      await tapText(tester, t('common.try_again'));
      expect(byKey('cards-due'), findsNothing);
    });

    testWidgets('has no card without the module', (tester) async {
      final h = CardHarness(permissions: everyRight);
      await h.pump(tester, small: true);
      expect(byKey('nav-cards'), findsNothing);
      expect(byKey('cards-due'), findsNothing);
      expect(h.api.sent('GET /cards'), isEmpty);
    });
  });

  group('an account that is a card', () {
    Future<void> account(WidgetTester tester, CardHarness h, String id) => h.start(
      tester,
      (context) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AccountScreen(id: id))),
    );

    testWidgets('leads to it', (tester) async {
      final h = CardHarness();
      await account(tester, h, 'visa');
      await tapKey(tester, 'to-card');
      expect(byKey('card-due'), findsOneWidget);
    });

    testWidgets('does not without the right to see cards, and no other account does', (tester) async {
      await account(tester, CardHarness(permissions: everyRight), 'visa');
      expect(byKey('to-card'), findsNothing);
      await tester.pumpWidget(const SizedBox());
      await account(tester, CardHarness(), 'salary');
      expect(byKey('to-card'), findsNothing);
    });
  });
}
