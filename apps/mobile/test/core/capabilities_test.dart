import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/settings/accept_invitation_screen.dart';
import 'package:malyaty/app/settings/data/settings_models.dart';
import 'package:malyaty/app/shell/shell_nav.dart';
import 'package:malyaty/core/session/capabilities.dart';
import 'package:material_ui/material_ui.dart';

import '../support/fixtures.dart';
import '../support/harness.dart';

void main() {
  final features = FeatureIndex([fixtureFeature()]);

  test('reads the whole answer', () {
    final json = fullCapabilitiesJson()
      ..['modules'] = {
        'projects': {'state': 'available'},
        'custody': {'state': 'unavailable', 'reason': 'workspace_type'},
      }
      ..['fields'] = {'transaction.project': false, 'transaction.cost_center': true}
      ..['limits'] = {
        'ai_credits': {'used': 12, 'limit': 100, 'period': '2027-01'},
        'members': {'used': 2, 'limit': null, 'period': null},
      };
    final capabilities = Capabilities.fromJson(json);

    expect(capabilities.workspaceId, '01WSHOME');
    expect(capabilities.baseCurrency, 'EGP');
    expect(capabilities.can('tenancy.manage'), isTrue);
    expect(capabilities.can('accounts.view'), isFalse);
    expect(capabilities.modules['custody']!.reason, 'workspace_type');
    expect(capabilities.nav.first.route, '/app');
    expect(capabilities.navMore.single.module, 'zakat');
    expect(capabilities.field('transaction.cost_center'), isTrue);
    expect(capabilities.field('transaction.project'), isFalse);
    expect(capabilities.field('transaction.unheard_of'), isFalse);
    expect(capabilities.limits['ai_credits']!.used, 12);
    expect(capabilities.limits['members']!.limit, isNull);
  });

  test('a role keeps the permissions of a module that is off, but they are worth nothing', () {
    bool canWhen(String? state) => Capabilities.fromJson({
      ...capabilitiesJson(permissions: ['time_tracking.create']),
      'modules': {
        if (state != null) 'time_tracking': {'state': state},
      },
    }).can('time_tracking.create');
    expect(canWhen('enabled'), isTrue);
    // Hidden by this member only: it works.
    expect(canWhen('hidden'), isTrue);
    expect(canWhen(null), isTrue);
    expect(canWhen('available'), isFalse);
    expect(canWhen('unavailable'), isFalse);
  });

  test('does not fall over missing or unexpected values', () {
    final empty = Capabilities.fromJson(const {});
    expect(empty.nav, isEmpty);
    expect(empty.permissions, isEmpty);
    final odd = Capabilities.fromJson(const {
      'nav': 'none',
      'widgets': [1, null],
      'modules': ['x'],
      'fields': {'a': 'yes'},
      'brand_new': true,
    });
    expect(odd.nav, isEmpty);
    expect(odd.widgets, isEmpty);
    expect(odd.fields, isEmpty);
  });

  test('the bar takes the first four known entries, More the rest', () {
    final nav = ShellNav.from(Capabilities.fromJson(fullCapabilitiesJson()), features);
    expect(nav.bar.map((d) => d.key), ['dashboard', 'transactions', 'commitments', 'budgets']);
    expect(nav.bar.first.isHome, isTrue);
    expect(nav.more.map((d) => d.key), ['clients']);
    expect(nav.available.map((e) => e.key), ['zakat']);
  });

  test('with empty lists there is still a home', () {
    final nav = ShellNav.from(Capabilities.fromJson(capabilitiesJson()), features);
    expect(nav.bar.single.isHome, isTrue);
    expect(nav.more, isEmpty);
    expect(ShellNav.from(null, features).bar.single.isHome, isTrue);
  });

  test('the home layout is hero, tiles, actions, lists, without unknown keys', () {
    final sections = buildHomeLayout(Capabilities.fromJson(fullCapabilitiesJson()), features);
    expect(sections, hasLength(4));
    expect((sections[0] as HomeWidgetRow).entries.single.key, 'safe_to_spend');
    expect((sections[1] as HomeWidgetRow).entries.map((e) => e.key), ['balance', 'due']);
    expect((sections[2] as HomeQuickActions).keys, [
      'transaction.expense',
      'transaction.income',
      'transaction.transfer',
    ]);
    expect((sections[3] as HomeWidgetRow).entries.single.key, 'upcoming');
    expect(buildHomeLayout(Capabilities.fromJson(capabilitiesJson()), features), isEmpty);
    expect(buildHomeLayout(Capabilities.fromJson(fullCapabilitiesJson()), FeatureIndex(const [])), isEmpty);
  });

  test('the home opens with the hero of the features, and its tile stands before one that comes next', () {
    Widget nothing(BuildContext context, WidgetEntry entry) => const SizedBox.shrink();
    final known = FeatureIndex([
      Feature(
        key: 'a',
        hero: 'spend',
        heroTile: nothing,
        homeWidgets: {
          for (final key in ['spend', 'balance', 'list']) key: nothing,
        },
      ),
    ]);
    List<String> layout(Map<String, String> widgets) => [
      for (final section in buildHomeLayout(
        Capabilities.fromJson({
          'widgets': [
            for (final MapEntry(:key, value: size) in widgets.entries) {'key': key, 'size': size},
          ],
        }),
        known,
      ))
        (section as HomeWidgetRow).entries.map((entry) => entry.key).join(' '),
    ];
    expect(layout({'balance': 'sm', 'list': 'md', 'spend': 'lg'}), [
      'spend',
      '${FeatureIndex.heroTileKey} balance',
      'list',
    ]);
    expect(layout({'list': 'md', 'spend': 'lg', 'balance': 'sm'}), ['spend', 'list', 'balance']);
    expect(layout({'list': 'md', 'balance': 'sm'}), ['list', 'balance']);
  });

  test('hiding a module keeps the rest of the preferences', () {
    final prefs = UiPrefs.fromJson(const {
      'hidden_modules': ['goals'],
      'dashboard_layout': {
        'order': ['b', 'a'],
        'hidden': ['c'],
      },
      'nav_order': ['x'],
      'quick_actions': ['y'],
    });
    expect(prefs.withHiddenModules(['goals', 'zakat']).toJson(), {
      'hidden_modules': ['goals', 'zakat'],
      'dashboard_layout': {
        'order': ['b', 'a'],
        'hidden': ['c'],
      },
      'nav_order': ['x'],
      'quick_actions': ['y'],
    });
  });

  test('an invitation is read from a link, a path or a bare token', () {
    expect(invitationTokenFrom('https://app.example.com/invites/abc123?x=1'), 'abc123');
    expect(invitationTokenFrom(' https://app.example.com/ar/invites/abc123 \n'), 'abc123');
    expect(invitationTokenFrom('/invites/abc123'), 'abc123');
    expect(invitationTokenFrom('abc123'), 'abc123');
    for (final bad in [null, '', '  ', '/', 'https://example.com/other', 'two words']) {
      expect(invitationTokenFrom(bad), isNull, reason: '$bad');
    }
  });
}
