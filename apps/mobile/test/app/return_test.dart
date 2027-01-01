import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart' show accountsLoaderProvider;
import 'package:material_ui/material_ui.dart';

import '../features/transactions/support.dart';
import '../support/harness.dart';

/// What loads again when somebody comes back to the app after a while.
void main() {
  const routes = ['GET /me/capabilities', 'GET /accounts', 'GET /transactions'];

  /// The home page, with the accounts loaded as some screen asked for them.
  Future<EntriesHarness> open(WidgetTester tester) async {
    final h = EntriesHarness();
    await h.pump(tester);
    h.container.listen(accountsLoaderProvider, (_, _) {});
    await tester.pumpAndSettle();
    return h;
  }

  List<int> asked(EntriesHarness h) => [for (final route in routes) h.api.sent(route).length];

  Future<void> leaveFor(WidgetTester tester, Harness h, Duration time) async {
    await background(tester);
    h.now = h.now.add(time);
    await foreground(tester);
  }

  testWidgets('what changed on the web is there, and nothing is asked for too often', (tester) async {
    final h = await open(tester);
    final before = asked(h);
    await leaveFor(tester, h, const Duration(minutes: 1));
    expect(asked(h), before);

    h.entries = [entryJson('web', description: 'من الويب'), ...h.entries];
    h.knows('web');
    await leaveFor(tester, h, const Duration(minutes: 10));
    final after = asked(h);
    for (var i = 0; i < routes.length; i++) {
      expect(after[i], greaterThan(before[i]), reason: routes[i]);
    }
    await scrollTo(tester, byKey('recent-web'));
    expect(find.text('من الويب'), findsOneWidget);

    await leaveFor(tester, h, const Duration(minutes: 1));
    expect(asked(h), after);
  });

  testWidgets('what is on the screen stays without a connection', (tester) async {
    final h = await open(tester);
    await scrollTo(tester, byKey('recent-e1'));
    for (final route in routes) {
      h.api.fails(route, 503, 'unavailable');
    }
    await leaveFor(tester, h, const Duration(minutes: 10));
    expect(byKey('recent-e1'), findsOneWidget);
  });

  testWidgets('nothing loads under what is being typed, and it does on the next return', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'quick-action-transaction.expense');
    await fill(tester, 'entry-amount', '20');
    final before = asked(h);
    await leaveFor(tester, h, const Duration(minutes: 10));
    expect(asked(h), before);

    // Without the keyboard it is still not saved.
    FocusManager.instance.primaryFocus?.unfocus();
    await tester.pumpAndSettle();
    await leaveFor(tester, h, const Duration(minutes: 10));
    expect(asked(h), before);

    await goBack(tester);
    await tapText(tester, t('leave.unsaved'));
    await leaveFor(tester, h, const Duration(seconds: 10));
    expect(asked(h).first, greaterThan(before.first));
  });

  testWidgets('nor under a search', (tester) async {
    final h = EntriesHarness();
    await h.openList(tester);
    await type(tester, 'transactions-search', 'غداء');
    await tester.pumpAndSettle();
    final before = asked(h);
    await leaveFor(tester, h, const Duration(minutes: 10));
    expect(asked(h), before);
    expect(isAnythingUnsaved, isFalse);
  });

  testWidgets('nobody who signed out is asked for anything', (tester) async {
    final h = Harness(signedIn: false);
    await h.pump(tester);
    await leaveFor(tester, h, const Duration(minutes: 10));
    expect(h.api.sent('GET /me/capabilities'), isEmpty);
  });
}
