import 'package:flutter_test/flutter_test.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/locale_controller.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:material_ui/material_ui.dart';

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
    for (final key in ['workspace', 'members', 'roles', 'features', 'usage', 'activity']) {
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
      // A company has a name of its own: none is filled in.
      await tapVisible(tester, find.byKey(const ValueKey('workspace-persona-business')));
      await tapVisible(tester, find.byKey(const Key('workspace-create')));
      expect(h.api.sent('POST /workspaces'), isEmpty);
      await tapVisible(tester, find.byKey(const ValueKey('workspace-persona-essentials')));
      await scrollTo(tester, find.byKey(const Key('workspace-name')));
      await type(tester, 'workspace-name', 'Trip');
      await tapVisible(tester, find.byKey(const Key('workspace-create')));
      expect(h.api.lastBody('POST /workspaces'), {
        'type': 'personal',
        'persona': 'essentials',
        'name': 'Trip',
        'base_currency': 'EGP',
        'country': 'EG',
        'timezone': 'Africa/Cairo',
      });
      expect(find.text('Trip'), findsOneWidget);
    });

    testWidgets('a new workspace starts from where the phone is, and says so ($language)', (tester) async {
      final h = Harness(language: language)..timezone.name = 'Asia/Riyadh';
      h.api
        ..json('GET /me/workspaces', {'data': <Object>[]})
        ..json('POST /workspaces', {'data': workspaceJson(name: 'Trip')}, status: 201);
      await h.pump(tester, small: true);
      await scrollTo(tester, find.byKey(const Key('workspace-base_currency')));
      expect(find.textContaining('(SAR)'), findsOneWidget);
      expect(
        find.textContaining(text('workspace.base_currency_help', language: language)),
        findsOneWidget,
        reason: 'it can never change',
      );

      // Another country brings its currency and timezone along.
      await tapVisible(tester, find.byKey(const Key('workspace-country')));
      await type(tester, 'choice-search', language == 'ar' ? 'المانيا' : 'german');
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('choice-DE')));
      await tester.pumpAndSettle();
      expect(find.textContaining('(EUR)'), findsOneWidget);
      await scrollTo(tester, find.byKey(const Key('workspace-timezone')));
      expect(find.textContaining('Europe/Berlin'), findsOneWidget);

      // What was chosen by hand stays when the country changes again.
      await tapVisible(tester, find.byKey(const Key('workspace-base_currency')));
      await type(tester, 'choice-search', 'usd');
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('choice-USD')));
      await tester.pumpAndSettle();
      await tapVisible(tester, find.byKey(const Key('workspace-country')));
      await type(tester, 'choice-search', 'no such place');
      await tester.pumpAndSettle();
      expect(find.text(text('common.no_match', language: language)), findsOneWidget);
      await type(tester, 'choice-search', '');
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('choice-SA')));
      await tester.pumpAndSettle();

      await scrollTo(tester, find.byKey(const Key('workspace-name')));
      await type(tester, 'workspace-name', 'Trip');
      await tapVisible(tester, find.byKey(const Key('workspace-create')));
      expect(h.api.lastBody('POST /workspaces'), {
        'type': 'personal',
        'persona': 'essentials',
        'name': 'Trip',
        'base_currency': 'USD',
        'country': 'SA',
        'timezone': 'Asia/Riyadh',
      });
    });
  }

  testWidgets('who it is for decides the type and the name, until somebody types one', (tester) async {
    final h = Harness();
    h.api
      ..json('GET /me/workspaces', {'data': <Object>[]})
      ..json('POST /workspaces', {'data': workspaceJson(persona: 'freelancer')}, status: 201);
    await h.pump(tester);
    String name() => tester
        .widget<TextField>(
          find.descendant(of: find.byKey(const Key('workspace-name')), matching: find.byType(TextField)),
        )
        .controller!
        .text;
    Future<void> choose(String persona) => tapVisible(tester, find.byKey(ValueKey('workspace-persona-$persona')));
    expect(name(), text('workspace.name_default.essentials'));
    await choose('freelancer');
    expect(name(), text('workspace.name_default.freelancer'));
    await choose('business');
    expect(name(), isEmpty);
    await type(tester, 'workspace-name', 'Studio');
    await choose('freelancer');
    expect(name(), 'Studio');
    await tapVisible(tester, find.byKey(const Key('workspace-create')));
    expect(
      h.api.lastBody('POST /workspaces'),
      allOf(containsPair('type', 'personal'), containsPair('persona', 'freelancer'), containsPair('name', 'Studio')),
    );
  });

  testWidgets('a new workspace opens the first step of a feature, over the home page', (tester) async {
    final h = Harness(
      features: [
        Feature(
          key: 'a',
          firstStep: (_) => Scaffold(appBar: AppBar(), body: const Text('first step')),
        ),
        Feature(key: 'b', firstStep: (_) => const Text('never this one')),
      ],
    );
    h.api
      ..json('GET /me/workspaces', {'data': <Object>[]})
      ..json('POST /workspaces', {'data': workspaceJson(name: 'Trip')}, status: 201);
    await h.pump(tester);
    expect(find.text('first step'), findsNothing);
    await tapVisible(tester, find.byKey(const Key('workspace-create')));
    expect(find.text('first step'), findsOneWidget);
    await goBack(tester);
    expect(find.text('Trip'), findsOneWidget);
  });

  testWidgets('runs what a feature does at the start once, also when nobody is signed in', (tester) async {
    final started = <String>[];
    Feature feature(String key) => Feature(key: key, onStart: (ref) => started.add('$key ${ref.context.mounted}'));
    final h = Harness(
      signedIn: false,
      features: [
        feature('first'),
        const Feature(key: 'none'),
        feature('second'),
      ],
    );
    await h.pump(tester);
    expect(started, ['first true', 'second true']);
    await background(tester);
    await foreground(tester);
    h.container.read(localeProvider.notifier).set(const Locale('en'));
    await tester.pumpAndSettle();
    expect(started, hasLength(2));
  });

  group('what a feature adds without touching the shell', () {
    final chosen = <String>[];
    final feature = Feature(
      key: 'notices',
      settingsSections: [
        SettingsSection(
          key: 'notices',
          group: SettingsGroup.account,
          icon: LucideIcons.bell,
          labelKey: 'notices.settings',
          order: 25,
          builder: (_) => const Scaffold(body: Text('screen:notices')),
        ),
        SettingsSection(
          key: 'hooks',
          group: SettingsGroup.workspace,
          icon: LucideIcons.webhook,
          labelKey: 'notices.hooks',
          permission: 'hooks.view',
          builder: (_) => const Scaffold(body: Text('screen:hooks')),
        ),
      ],
      headerActions: [
        HeaderAction(
          key: 'later',
          icon: LucideIcons.search,
          labelKey: 'notices.search',
          order: 20,
          onSelected: (_, _) => chosen.add('later'),
        ),
        HeaderAction(
          key: 'bell',
          icon: LucideIcons.bell,
          labelKey: 'notices.bell',
          order: 10,
          count: (_) => 120,
          onSelected: (_, _) => chosen.add('bell'),
        ),
        HeaderAction(
          key: 'secret',
          icon: LucideIcons.lock,
          labelKey: 'notices.search',
          permission: 'hooks.view',
          onSelected: (_, _) {},
        ),
      ],
      strings: const {
        'ar': {
          'notices.settings': 'الإشعارات',
          'notices.hooks': 'الربط',
          'notices.bell': 'الإشعارات',
          'notices.search': 'بحث',
        },
        'en': {
          'notices.settings': 'Notifications',
          'notices.hooks': 'Webhooks',
          'notices.bell': 'Notifications',
          'notices.search': 'Search',
        },
      },
    );

    for (final language in ['ar', 'en']) {
      testWidgets('buttons in the header, in order, with a count ($language)', (tester) async {
        chosen.clear();
        await Harness(language: language, features: [feature]).pump(tester, small: true);
        final bell = find.byKey(const ValueKey('header-action-bell'));
        final later = find.byKey(const ValueKey('header-action-later'));
        final gap = tester.getCenter(later).dx - tester.getCenter(bell).dx;
        expect(gap, language == 'ar' ? isNegative : isPositive);
        expect(find.text('99+'), findsOneWidget);
        expect(find.byKey(const ValueKey('header-action-secret')), findsNothing, reason: 'needs a permission');
        await tester.tap(bell);
        expect(chosen, ['bell']);
      });

      testWidgets('rows among the settings of its group ($language)', (tester) async {
        final h = Harness(language: language, features: [feature]);
        await h.pump(tester, small: true);
        await tester.tap(more);
        await tester.pumpAndSettle();
        await scrollTo(tester, find.byKey(const Key('more-invitation')));
        expect(find.byKey(const Key('more-hooks')), findsNothing, reason: 'needs a permission');
        await scrollTo(tester, find.byKey(const Key('more-notices')));
        double top(String key) => tester.getTopLeft(find.byKey(Key(key))).dy;
        expect(top('more-notices'), greaterThan(top('more-two-factor')));
        expect(top('more-notices'), lessThan(top('more-devices')));
        await tapVisible(tester, find.byKey(const Key('more-notices')));
        expect(find.text('screen:notices'), findsOneWidget);
      });
    }

    testWidgets('follows the permissions', (tester) async {
      final h = Harness(features: [feature])
        ..api.json('GET /me/capabilities', capabilitiesJson(permissions: ['tenancy.view', 'hooks.view']));
      await h.pump(tester);
      expect(find.byKey(const ValueKey('header-action-secret')), findsOneWidget);
      await tester.tap(more);
      await tester.pumpAndSettle();
      await scrollTo(tester, find.byKey(const Key('more-hooks')));
    });
  });

  group('"Confirm your email" goes away once it is confirmed', () {
    final notice = find.text(text('home.confirm_email'));

    testWidgets('by pulling the home screen down', (tester) async {
      final h = Harness(user: userJson(verified: false));
      await h.pump(tester);
      expect(notice, findsOneWidget);
      h.api.json('GET /me', {'data': userJson()});
      await tester.fling(find.byType(Scrollable).first, const Offset(0, 400), 1000);
      await tester.pumpAndSettle();
      expect(notice, findsNothing);
    });

    testWidgets('by coming back from the browser', (tester) async {
      final h = Harness(user: userJson(verified: false));
      await h.pump(tester);
      final before = h.api.sent('GET /me').length;

      // A dialog of the system is not leaving the app.
      for (final state in [AppLifecycleState.inactive, AppLifecycleState.resumed]) {
        tester.binding.handleAppLifecycleStateChanged(state);
      }
      await tester.pumpAndSettle();
      expect(h.api.sent('GET /me'), hasLength(before));

      h.api.json('GET /me', {'data': userJson()});
      await background(tester);
      await foreground(tester);
      expect(notice, findsNothing);
    });
  });
}
