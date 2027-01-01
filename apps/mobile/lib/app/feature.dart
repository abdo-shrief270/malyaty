import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../core/session/capabilities.dart';
import 'feature_registry.dart';

/// Builds one dashboard widget of the home screen. [entry] is what the capabilities say about it (its `size`).
/// The widget is self-contained: it reads its own data and shows its own loading, empty and error states.
typedef HomeWidgetBuilder = Widget Function(BuildContext context, WidgetEntry entry);

/// A quick action of the home screen ("Spent", "Received", "Moved"): an icon, a word and what happens on a tap.
class QuickAction {
  const QuickAction({required this.icon, required this.labelKey, required this.onSelected});

  final IconData icon;

  /// A key of the feature's [Feature.strings].
  final String labelKey;

  /// Usually opens a sheet or pushes a screen.
  final void Function(BuildContext context, WidgetRef ref) onSelected;
}

/// Where a [SettingsSection] stands on "More".
enum SettingsGroup {
  /// About the current workspace.
  workspace,

  /// About the signed-in user and this phone.
  account,
}

/// A row a feature adds to the settings on "More" (notification preferences, API tokens...), as the web's
/// `registerSettingsSections`.
class SettingsSection {
  const SettingsSection({
    required this.key,
    required this.group,
    required this.icon,
    required this.labelKey,
    required this.builder,
    this.permission,
    this.isShown,
    this.order = 100,
  });

  final String key;
  final SettingsGroup group;
  final IconData icon;

  /// A key of the feature's [Feature.strings].
  final String labelKey;

  /// The screen the row opens.
  final WidgetBuilder builder;

  /// Shown only to members who hold this permission key in the capabilities.
  final String? permission;

  /// For a row that depends on something the capabilities do not say. Watch providers with `ref`.
  final bool Function(WidgetRef ref)? isShown;

  /// The place inside the group. The shell's own rows use 10, 20, 30...
  final int order;
}

/// A round button in the header of the home screen, before the eye that hides amounts: the notifications bell.
class HeaderAction {
  const HeaderAction({
    required this.key,
    required this.icon,
    required this.labelKey,
    required this.onSelected,
    this.permission,
    this.count,
    this.order = 100,
  });

  final String key;
  final IconData icon;

  /// A key of the feature's [Feature.strings], read by screen readers and shown as a tooltip.
  final String labelKey;
  final void Function(BuildContext context, WidgetRef ref) onSelected;

  /// Shown only to members who hold this permission key in the capabilities.
  final String? permission;

  /// The number on the button (unread notifications). Watch providers with `ref`; null and 0 show nothing.
  final int? Function(WidgetRef ref)? count;
  final int order;
}

/// What one feature module (`lib/features/<module>/`) adds to the shell. Everything is registered by key and shown
/// only when `GET /me/capabilities` names that key: a feature never decides by itself that it exists (CLAUDE.md
/// rule 6), and a key the capabilities name that no feature registered is ignored.
class Feature {
  const Feature({
    required this.key,
    this.screens = const {},
    this.homeWidgets = const {},
    this.hero,
    this.heroTile,
    this.quickActions = const {},
    this.settingsSections = const [],
    this.headerActions = const [],
    this.icons = const {},
    this.strings = const {},
    this.firstStep,
    this.welcome,
    this.onStart,
    this.onReturn,
  });

  /// The module's folder name, for error messages.
  final String key;

  /// Screens by the `key` of a `nav` entry. The entry's label is the string `nav.<key>` in [strings].
  final Map<String, WidgetBuilder> screens;

  /// Dashboard widgets by the `key` of a `widgets` entry.
  final Map<String, HomeWidgetBuilder> homeWidgets;

  /// The one of [homeWidgets] that the home screen opens with, wherever the capabilities name it (design system §7).
  final String? hero;

  /// A stat tile that goes with [hero]: it stands in front of one that comes next. It comes and goes with the hero, so
  /// nobody arranges it by itself.
  final HomeWidgetBuilder? heroTile;

  /// Quick actions by their key in `quick_actions`, such as `transaction.expense`.
  final Map<String, QuickAction> quickActions;

  /// Rows for the settings on "More".
  final List<SettingsSection> settingsSections;

  /// Buttons for the header of the home screen.
  final List<HeaderAction> headerActions;

  /// Icons by the name the API uses in a `nav` entry's `icon`, for names the shell does not know yet.
  final Map<String, IconData> icons;

  /// The feature's strings: `{'ar': {...}, 'en': {...}}` with the same keys in both.
  final Map<String, Map<String, String>> strings;

  /// The screen that opens over the home page of a workspace somebody just created: the first thing to fill in. It says
  /// for itself when there is nothing to do, and can always be left for later. The first feature with one wins.
  final WidgetBuilder? firstStep;

  /// The first page of somebody who has no workspace yet, in the place of the shell's own form for one. Adding a
  /// workspace to the list closes it. No [firstStep] follows. The first feature with one wins.
  final WidgetBuilder? welcome;

  /// Runs once, right after the first frame of the app, also when nobody is signed in: for what an earlier run may have
  /// left on the phone. The capabilities are not there yet, so it asks the API for nothing and shows nothing.
  final void Function(WidgetRef ref)? onStart;

  /// Somebody signed in comes back to the app after a while, with nothing typed that is not saved: for loading again
  /// what may have changed elsewhere meanwhile. The capabilities load again by themselves, and with them what listens to
  /// them. It may run behind the app lock, so it shows nothing.
  final void Function(WidgetRef ref)? onReturn;
}

/// Everything the registered features bring, looked up by key.
class FeatureIndex {
  FeatureIndex(List<Feature> features) {
    for (final feature in features) {
      firstStep ??= feature.firstStep;
      welcome ??= feature.welcome;
      if (hero == null && feature.hero != null) {
        hero = feature.hero;
        if (feature.heroTile case final tile?) _homeWidgets[heroTileKey] = tile;
      }
      if (feature.onStart case final start?) starts.add(start);
      if (feature.onReturn case final comeBack?) returns.add(comeBack);
      // The first registration of a key wins, so a later feature cannot take over an earlier one's screen.
      feature.screens.forEach((key, value) => _screens.putIfAbsent(key, () => value));
      feature.homeWidgets.forEach((key, value) => _homeWidgets.putIfAbsent(key, () => value));
      feature.quickActions.forEach((key, value) => _quickActions.putIfAbsent(key, () => value));
      for (final section in feature.settingsSections) {
        _settingsSections.putIfAbsent(section.key, () => section);
      }
      for (final action in feature.headerActions) {
        _headerActions.putIfAbsent(action.key, () => action);
      }
      feature.icons.forEach((key, value) => _icons.putIfAbsent(key, () => value));
      feature.strings.forEach((language, values) {
        final target = strings.putIfAbsent(language, () => <String, String>{});
        values.forEach((key, value) => target.putIfAbsent(key, () => value));
      });
    }
  }

  final _screens = <String, WidgetBuilder>{};
  final _homeWidgets = <String, HomeWidgetBuilder>{};
  final _quickActions = <String, QuickAction>{};
  final _settingsSections = <String, SettingsSection>{};
  final _headerActions = <String, HeaderAction>{};
  final _icons = <String, IconData>{};

  /// The [Feature.firstStep] of a new workspace, if a feature has one.
  WidgetBuilder? firstStep;

  /// The [Feature.welcome] of somebody without a workspace, if a feature has one.
  WidgetBuilder? welcome;

  /// The [Feature.hero] of the home screen, if a feature has one.
  String? hero;

  /// What [homeWidget] has the [Feature.heroTile] under. No key of the API has a space.
  static const heroTileKey = 'hero tile';

  /// The features' [Feature.onStart], in the order of the registry.
  final starts = <void Function(WidgetRef ref)>[];

  /// The features' [Feature.onReturn], in the order of the registry.
  final returns = <void Function(WidgetRef ref)>[];

  /// The features' strings by language code, for the localisation delegate.
  final Map<String, Map<String, String>> strings = {};

  WidgetBuilder? screen(String navKey) => _screens[navKey];

  HomeWidgetBuilder? homeWidget(String key) => _homeWidgets[key];

  QuickAction? quickAction(String key) => _quickActions[key];

  /// The rows of [group] for a member with the rights [can] tells, in no particular order: "More" sorts them in among
  /// its own.
  List<SettingsSection> settingsSections(SettingsGroup group, bool Function(String permission) can) => [
    for (final section in _settingsSections.values)
      if (section.group == group && (section.permission == null || can(section.permission!))) section,
  ];

  /// The header's buttons for a member with the rights [can] tells, in order.
  List<HeaderAction> headerActions(bool Function(String permission) can) => inOrder([
    for (final action in _headerActions.values)
      if (action.permission == null || can(action.permission!)) (order: action.order, value: action),
  ]);

  /// The icon for a name from the API. An unknown name gets a neutral dot rather than nothing.
  IconData icon(String name) => _shellIcons[name] ?? _icons[name] ?? LucideIcons.circle;

  // The names are those of the outline icon set the design system uses on web and mobile (Lucide).
  static const _shellIcons = <String, IconData>{
    'home': LucideIcons.house,
    'house': LucideIcons.house,
    'list': LucideIcons.list,
    'calendar': LucideIcons.calendar,
    'calendar-clock': LucideIcons.calendarClock,
    'credit-card': LucideIcons.creditCard,
    'wallet': LucideIcons.wallet,
    'landmark': LucideIcons.landmark,
    'banknote': LucideIcons.banknote,
    'coins': LucideIcons.coins,
    'hand-coins': LucideIcons.handCoins,
    'piggy-bank': LucideIcons.piggyBank,
    'target': LucideIcons.target,
    'chart-pie': LucideIcons.chartPie,
    'chart-line': LucideIcons.chartLine,
    'chart-no-axes-column': LucideIcons.chartNoAxesColumn,
    'trending-up': LucideIcons.trendingUp,
    'repeat': LucideIcons.repeat,
    'receipt': LucideIcons.receipt,
    'file-text': LucideIcons.fileText,
    'file-spreadsheet': LucideIcons.fileSpreadsheet,
    'folder-kanban': LucideIcons.folderKanban,
    'briefcase': LucideIcons.briefcase,
    'clock': LucideIcons.clock,
    'users': LucideIcons.users,
    'contact': LucideIcons.contact,
    'handshake': LucideIcons.handshake,
    'building': LucideIcons.building,
    'building-2': LucideIcons.building2,
    'store': LucideIcons.store,
    'network': LucideIcons.network,
    'check': LucideIcons.check,
    'clipboard-check': LucideIcons.clipboardCheck,
    'inbox': LucideIcons.inbox,
    'car': LucideIcons.car,
    'gem': LucideIcons.gem,
    'moon-star': LucideIcons.moonStar,
    'calculator': LucideIcons.calculator,
    'tags': LucideIcons.tags,
    'paperclip': LucideIcons.paperclip,
    'split': LucideIcons.split,
    'sparkles': LucideIcons.sparkles,
    'bot': LucideIcons.bot,
    'upload': LucideIcons.upload,
    'workflow': LucideIcons.workflow,
    'webhook': LucideIcons.webhook,
    'key': LucideIcons.key,
    'bell': LucideIcons.bell,
    'settings': LucideIcons.settings,
    'puzzle': LucideIcons.puzzle,
    'gauge': LucideIcons.gauge,
    'shield': LucideIcons.shield,
  };
}

/// Sorted by `order`; what has the same order keeps the order it came in.
List<T> inOrder<T>(List<({int order, T value})> entries) {
  final indexed = entries.indexed.toList()
    ..sort((a, b) => a.$2.order != b.$2.order ? a.$2.order.compareTo(b.$2.order) : a.$1.compareTo(b.$1));
  return [for (final (_, entry) in indexed) entry.value];
}

/// The registered features. A test overrides it with fixture features.
final featuresProvider = Provider<FeatureIndex>((ref) => FeatureIndex(featureRegistry));
