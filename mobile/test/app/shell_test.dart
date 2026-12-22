import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/session/session_providers.dart';

import '../support/fakes.dart';
import '../support/fixtures.dart';
import '../support/harness.dart';

void main() {
  final more = find.byKey(const ValueKey('nav-\u0000more'));

  for (final language in ['ar', 'en']) {
    String t(String key, [Map<String, Object?> params = const {}]) => text(key, language: language, params: params);

    testWidgets('empty capabilities: home, More and one sentence ($language)', (tester) async {
      final h = Harness(language: language);
      await h.pump(tester, small: true);
      expect(find.text(t('home.empty')), findsOneWidget);
      expect(find.text(t('shell.home')), findsOneWidget);
      expect(find.text(t('shell.more')), findsOneWidget);

      // The bar sits at the bottom and leaves the screen to the content.
      final bar = tester.getRect(more);
      expect(bar.height, lessThan(80));
      expect(bar.bottom, greaterThan(600));

      await tapVisible(tester, find.text(t('home.empty_action')));
      expect(find.text(t('features.title')), findsOneWidget);
    });

    testWidgets('fixture capabilities: four entries, widgets and actions by key ($language)', (tester) async {
      final tapped = <String>[];
      final h = Harness(
        language: language,
        features: [fixtureFeature(onAction: tapped.add)],
      )..api.json('GET /me/capabilities', fullCapabilitiesJson());
      await h.pump(tester, small: true);

      for (final key in ['dashboard', 'transactions', 'commitments', 'budgets']) {
        expect(find.byKey(ValueKey('nav-$key')), findsOneWidget);
      }
      expect(find.byKey(const ValueKey('nav-clients')), findsNothing);
      expect(find.byKey(const ValueKey('nav-from_the_future')), findsNothing);
      // The first entry is at the start of the bar.
      final first = tester.getCenter(find.byKey(const ValueKey('nav-dashboard'))).dx;
      expect(first, language == 'ar' ? greaterThan(200) : lessThan(120));

      await scrollTo(tester, find.byKey(const ValueKey('home-widget-safe_to_spend')));
      expect(find.text('4,250'), findsOneWidget);
      await tapVisible(tester, find.byKey(const ValueKey('quick-action-transaction.income')));
      expect(tapped, ['transaction.income']);
      await scrollTo(tester, find.byKey(const ValueKey('home-widget-upcoming')));

      await tester.tap(find.byKey(const ValueKey('nav-transactions')));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('screen-transactions')), findsOneWidget);
    });

    testWidgets('More: the rest of the navigation, then what is off, faded and collapsed ($language)', (tester) async {
      final h = Harness(language: language, features: [fixtureFeature()])
        ..api.json('GET /me/capabilities', fullCapabilitiesJson())
        ..api.json('GET /modules', modulesJson());
      await h.pump(tester, small: true);
      await tester.tap(more);
      await tester.pumpAndSettle();

      expect(find.byKey(const ValueKey('more-available-zakat')), findsNothing);
      await tapVisible(tester, find.byKey(const Key('more-available')));
      expect(find.text(t('modules.zakat.name')), findsOneWidget);

      await tapVisible(tester, find.byKey(const ValueKey('more-nav-clients')));
      expect(find.byKey(const ValueKey('screen-clients')), findsOneWidget);
      Navigator.of(tester.element(find.byKey(const ValueKey('screen-clients')))).pop();
      await tester.pumpAndSettle();

      for (final key in ['workspace', 'members', 'roles', 'features', 'usage', 'profile', 'devices', 'lock']) {
        await scrollTo(tester, find.byKey(Key('more-$key')));
      }
      await scrollTo(tester, find.byKey(const Key('more-sign-out')));
    });
  }

  testWidgets('controls follow the permissions, not the role name', (tester) async {
    final h = Harness()..api.json('GET /me/capabilities', capabilitiesJson(permissions: const []));
    await h.pump(tester);
    expect(find.text(text('home.empty_action')), findsNothing);
    await tester.tap(more);
    await tester.pumpAndSettle();
    for (final key in ['workspace', 'members', 'roles', 'features', 'usage']) {
      expect(find.byKey(Key('more-$key')), findsNothing, reason: key);
    }
    expect(find.byKey(const Key('more-invitation')), findsOneWidget);
  });

  testWidgets('the eye hides every amount and is remembered', (tester) async {
    final h = Harness(features: [fixtureFeature()])..api.json('GET /me/capabilities', fullCapabilitiesJson());
    await h.pump(tester);
    expect(find.text('+2,000'), findsOneWidget);
    await tester.tap(find.byTooltip(text('privacy.hide_balances')));
    await tester.pumpAndSettle();
    expect(find.text('4,250'), findsNothing);
    expect(find.text('+2,000'), findsNothing);
    expect(find.text('••••'), findsNWidgets(5));
    expect(h.prefs.values['privacy.hide_balances'], '1');
  });

  testWidgets('capabilities that fail show an error with a way to try again', (tester) async {
    final h = Harness()..api.fails('GET /me/capabilities', 500, 'server_error', message: '');
    await h.pump(tester);
    expect(find.text(text('error.generic')), findsOneWidget);
    h.api.json('GET /me/capabilities', capabilitiesJson());
    await tapVisible(tester, find.text(text('common.try_again')));
    expect(find.text(text('home.empty')), findsOneWidget);
  });

  testWidgets('without a connection the last capabilities are shown with a notice', (tester) async {
    final h = Harness(features: [fixtureFeature()])..api.json('GET /me/capabilities', fullCapabilitiesJson());
    await h.pump(tester);
    h.api.offline = true;
    h.container.invalidate(capabilitiesLoaderProvider);
    await tester.pumpAndSettle();
    expect(find.text(text('home.offline')), findsOneWidget);
    expect(find.text('4,250'), findsOneWidget);
  });

  testWidgets('switching the workspace starts again from its own home', (tester) async {
    final h = Harness(features: [fixtureFeature()]);
    h.api
      ..json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', type: 'business', name: 'Al Nour Store')],
      })
      ..on(
        'GET /me/capabilities',
        (r) => FakeApi.jsonResponse(
          r.headers['X-Workspace-Id'] == '01WSSHOP'
              ? fullCapabilitiesJson(workspaceId: '01WSSHOP')
              : capabilitiesJson(),
        ),
      );
    await h.pump(tester);
    expect(find.byKey(const ValueKey('nav-transactions')), findsNothing);
    await tester.tap(find.byKey(const Key('workspace-switcher')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('workspace-01WSSHOP')));
    await tester.pumpAndSettle();
    expect(find.text('Al Nour Store'), findsOneWidget);
    expect(find.byKey(const ValueKey('nav-transactions')), findsOneWidget);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('a user without a workspace creates the first one ($language)', (tester) async {
      final h = Harness(language: language);
      h.api
        ..json('GET /me/workspaces', {'data': <Object>[]})
        ..json('POST /workspaces', {'data': workspaceJson(name: 'Trip')}, status: 201);
      await h.pump(tester, small: true);
      await tapVisible(tester, find.byKey(const Key('workspace-create')));
      expect(h.api.sent('POST /workspaces'), isEmpty);
      await scrollTo(tester, find.byKey(const Key('workspace-name')));
      await type(tester, 'workspace-name', 'Trip');
      await tapVisible(tester, find.byKey(const Key('workspace-create')));
      expect(h.api.lastBody('POST /workspaces'), {'type': 'personal', 'name': 'Trip'});
      expect(find.text('Trip'), findsOneWidget);
    });
  }
}
