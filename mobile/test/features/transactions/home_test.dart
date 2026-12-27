import 'package:flutter_test/flutter_test.dart';

import '../../support/harness.dart';
import 'support.dart';

void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('home shows the last few and leads to all of them ($language)', (tester) async {
      final h = EntriesHarness(language: language);
      h.entries = [for (var i = 0; i < 8; i++) entryJson('n$i', description: 'رقم $i')];
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('recent-n4'));
      expect(byKey('recent-n5'), findsNothing);
      expect(tester.takeException(), isNull);
      await tapText(tester, t('transactions.recent_all', language: language));
      expect(byKey('transactions-search'), findsOneWidget);
    });
  }

  testWidgets('without one it leads to the first, and shows it afterwards', (tester) async {
    final h = EntriesHarness()..entries = [];
    await h.pump(tester, small: true);
    await scrollTo(tester, find.text(t('transactions.recent_empty')));
    await tapText(tester, t('transactions.add'));
    await fill(tester, 'entry-amount', '12');
    await tapKey(tester, 'entry-save');
    await scrollTo(tester, byKey('recent-made1'));
  });

  testWidgets('somebody who only looks gets no button for a first one', (tester) async {
    final h = EntriesHarness(permissions: viewerRights)..entries = [];
    await h.pump(tester, small: true);
    await scrollTo(tester, find.text(t('transactions.empty_read_only')));
    expect(find.text(t('transactions.add')), findsNothing);
    expect(byKey('quick-action-transaction.expense'), findsNothing);
  });

  testWidgets('a failure can be tried again', (tester) async {
    final h = EntriesHarness();
    h.api.fails('GET /transactions', 500, 'server_error');
    await h.pump(tester, small: true);
    await scrollTo(tester, find.text(t('common.try_again')));
  });

  testWidgets('the quick actions open the form with their type', (tester) async {
    final h = EntriesHarness();
    await h.pump(tester, small: true);
    for (final (type, has) in [('expense', 'entry-category'), ('income', 'entry-category'), ('transfer', 'entry-to')]) {
      await tapKey(tester, 'quick-action-transaction.$type');
      expect(byKey(has), findsOneWidget);
      await tapKey(tester, 'entry-more');
      expect(byKey('entry-split'), type == 'transfer' ? findsNothing : findsOneWidget);
      await goBack(tester);
    }
  });

  testWidgets('nothing of the last workspace shows in the next', (tester) async {
    final h = EntriesHarness();
    await h.pump(tester);
    await scrollTo(tester, byKey('recent-e1'));
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('recent-e1'), findsNothing);
  });
}
