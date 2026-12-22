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

/// What one feature module (`lib/features/<module>/`) adds to the shell. Everything is registered by key and shown
/// only when `GET /me/capabilities` names that key: a feature never decides by itself that it exists (CLAUDE.md
/// rule 6), and a key the capabilities name that no feature registered is ignored.
class Feature {
  const Feature({
    required this.key,
    this.screens = const {},
    this.homeWidgets = const {},
    this.quickActions = const {},
    this.icons = const {},
    this.strings = const {},
  });

  /// The module's folder name, for error messages.
  final String key;

  /// Screens by the `key` of a `nav` entry. The entry's label is the string `nav.<key>` in [strings].
  final Map<String, WidgetBuilder> screens;

  /// Dashboard widgets by the `key` of a `widgets` entry.
  final Map<String, HomeWidgetBuilder> homeWidgets;

  /// Quick actions by their key in `quick_actions`, such as `transaction.expense`.
  final Map<String, QuickAction> quickActions;

  /// Icons by the name the API uses in a `nav` entry's `icon`, for names the shell does not know yet.
  final Map<String, IconData> icons;

  /// The feature's strings: `{'ar': {...}, 'en': {...}}` with the same keys in both.
  final Map<String, Map<String, String>> strings;
}

/// Everything the registered features bring, looked up by key.
class FeatureIndex {
  FeatureIndex(List<Feature> features) {
    for (final feature in features) {
      // The first registration of a key wins, so a later feature cannot take over an earlier one's screen.
      feature.screens.forEach((key, value) => _screens.putIfAbsent(key, () => value));
      feature.homeWidgets.forEach((key, value) => _homeWidgets.putIfAbsent(key, () => value));
      feature.quickActions.forEach((key, value) => _quickActions.putIfAbsent(key, () => value));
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
  final _icons = <String, IconData>{};

  /// The features' strings by language code, for the localisation delegate.
  final Map<String, Map<String, String>> strings = {};

  WidgetBuilder? screen(String navKey) => _screens[navKey];

  HomeWidgetBuilder? homeWidget(String key) => _homeWidgets[key];

  QuickAction? quickAction(String key) => _quickActions[key];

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

/// The registered features. A test overrides it with fixture features.
final featuresProvider = Provider<FeatureIndex>((ref) => FeatureIndex(featureRegistry));
