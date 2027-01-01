import '../../core/session/capabilities.dart';
import '../feature.dart';

/// One destination of the shell: the home screen or a feature's screen.
class ShellDestination {
  const ShellDestination({required this.key, required this.icon, required this.isHome});

  /// The `key` of the `nav` entry.
  final String key;

  /// The entry's icon name.
  final String icon;

  /// The app's home: the entry whose route is the root of the app, `/app`. The shell owns that screen.
  final bool isHome;
}

/// The navigation of the shell, built only from the capabilities (CLAUDE.md rule 6, docs/04 §6).
class ShellNav {
  const ShellNav({required this.bar, required this.more, required this.available});

  /// The bottom bar: the first four entries. "More" is added after them by the bar itself.
  final List<ShellDestination> bar;

  /// The rest of the entries, listed first on the "More" screen.
  final List<ShellDestination> more;

  /// `nav_more`: modules that are off but could be switched on, shown faded at the end of "More".
  final List<NavMoreEntry> available;

  static const homeRoute = '/app';
  static const barSize = 4;

  /// Rules:
  /// - an entry is shown when a registered feature has a screen for its key; an unknown key is ignored, so the API
  ///   can ship a module before the app does;
  /// - the entry that routes to `/app` is the home screen, which belongs to the shell;
  /// - when the capabilities name no such entry (no dashboard module yet), Home still comes first: the app always
  ///   has a home.
  factory ShellNav.from(Capabilities? capabilities, FeatureIndex features) {
    final destinations = <ShellDestination>[
      for (final entry in capabilities?.nav ?? const <NavEntry>[])
        if (entry.route == homeRoute)
          ShellDestination(key: entry.key, icon: entry.icon, isHome: true)
        else if (features.screen(entry.key) != null)
          ShellDestination(key: entry.key, icon: entry.icon, isHome: false),
    ];
    if (!destinations.any((d) => d.isHome)) {
      destinations.insert(0, const ShellDestination(key: 'home', icon: 'home', isHome: true));
    }
    return ShellNav(
      bar: destinations.take(barSize).toList(),
      more: destinations.skip(barSize).toList(),
      available: capabilities?.navMore ?? const [],
    );
  }
}

/// One block of the home screen.
sealed class HomeSection {
  const HomeSection();
}

/// One full-width widget, or one or two half-width (`sm`) tiles side by side.
class HomeWidgetRow extends HomeSection {
  const HomeWidgetRow(this.entries, {required this.half});

  final List<WidgetEntry> entries;
  final bool half;
}

/// The action tiles, three per row, the first one primary.
class HomeQuickActions extends HomeSection {
  const HomeQuickActions(this.keys);

  final List<String> keys;
}

/// Lays the home screen out in the fixed order of the design system (§7): hero, stat tiles, action tiles, lists.
/// The content is whatever the capabilities give, in their order; keys no feature registered are ignored.
///
/// `sm` widgets are stat tiles, two per row; every other size takes the full width. The action tiles come after the
/// first widget and the stat tiles that follow it directly. The first widget is the hero of the features, when it is
/// among them ([Feature.hero]).
List<HomeSection> buildHomeLayout(Capabilities capabilities, FeatureIndex features) {
  final known = capabilities.widgets.where((w) => features.homeWidget(w.key) != null).toList();
  final hero = known.where((w) => w.key == features.hero).firstOrNull;
  final others = [...known.where((w) => w != hero)];
  final widgets = [
    ?hero,
    // Alone it would leave half of the row empty.
    if (hero != null && others.firstOrNull?.size == 'sm' && features.homeWidget(FeatureIndex.heroTileKey) != null)
      const WidgetEntry(key: FeatureIndex.heroTileKey, size: 'sm'),
    ...others,
  ];
  final actions = capabilities.quickActions.where((key) => features.quickAction(key) != null).toList();

  final rows = <HomeWidgetRow>[];
  for (final entry in widgets) {
    if (entry.size != 'sm') {
      rows.add(HomeWidgetRow([entry], half: false));
    } else if (rows.isNotEmpty && rows.last.half && rows.last.entries.length < 2) {
      rows.last.entries.add(entry);
    } else {
      rows.add(HomeWidgetRow([entry], half: true));
    }
  }

  var lead = rows.isNotEmpty && !rows.first.half ? 1 : 0;
  while (lead < rows.length && rows[lead].half) {
    lead++;
  }
  return [...rows.take(lead), if (actions.isNotEmpty) HomeQuickActions(actions), ...rows.skip(lead)];
}
