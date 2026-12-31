import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart' show AccountScreen;
import 'package:malyaty/features/contacts/contacts_feature.dart' show openContact;
import 'package:material_ui/material_ui.dart';

import '../../support/harness.dart';
import 'support.dart';

/// The way from the screen of an account and of a contact to their transactions.
void main() {
  Future<void> openAccount(BuildContext context, String id) =>
      Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AccountScreen(id: id)));

  Map<String, String> asked(EntriesHarness h) => h.api.sent('GET /transactions').last.url.queryParameters;

  for (final language in ['ar', 'en']) {
    testWidgets('an account opens its transactions, and adds one with it chosen ($language)', (tester) async {
      final h = EntriesHarness(language: language);
      await h.start(tester, (context) => openAccount(context, 'salary'));
      await tapKey(tester, 'to-transactions');
      expect(asked(h)['filter[account_id]'], 'salary');
      expect(inside('filter-words', 'حساب الراتب'), findsOneWidget);
      await goBack(tester);
      await tapKey(tester, 'add-transaction');
      expect(inside('entry-account', 'حساب الراتب'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('a contact opens its transactions, and adds one with it chosen ($language)', (tester) async {
      final h = EntriesHarness(language: language);
      await h.start(tester, (context) => openContact(context, 'mona'));
      await tapKey(tester, 'to-transactions');
      expect(asked(h)['filter[contact_id]'], 'mona');
      await goBack(tester);
      await tapKey(tester, 'add-transaction');
      await fill(tester, 'entry-amount', '20');
      await tapKey(tester, 'entry-save');
      expect(h.api.lastBody('POST /transactions'), containsPair('contact_id', 'mona'));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('nothing is added to what is in the archive', (tester) async {
    final h = EntriesHarness();
    await h.start(tester, (context) => openAccount(context, 'old'));
    await scrollTo(tester, byKey('to-transactions'));
    expect(byKey('add-transaction'), findsNothing);
  });

  for (final (name, rights, inNav, sees, adds) in [
    ('somebody who only looks adds nothing', viewerRights, true, findsOneWidget, findsNothing),
    ('without the right there is nothing', otherRights, true, findsNothing, findsNothing),
    ('without the feature there is nothing', allRights, false, findsNothing, findsNothing),
  ]) {
    testWidgets(name, (tester) async {
      final h = EntriesHarness(permissions: rights);
      h.api.json('GET /me/capabilities', {
        ...h.capabilities('01WSHOME'),
        if (!inNav) ...{'nav': <Object>[], 'quick_actions': <Object>[], 'widgets': <Object>[]},
      });
      await h.start(tester, (context) => openAccount(context, 'salary'));
      expect(byKey('to-transactions'), sees);
      expect(byKey('add-transaction'), adds);
      await goBack(tester);
      unawaited(openContact(tester.element(find.byType(Scaffold).first), 'mona'));
      await tester.pumpAndSettle();
      expect(byKey('to-transactions'), sees);
      expect(byKey('add-transaction'), adds);
    });
  }
}
