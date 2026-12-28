import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/session/session_providers.dart';
import '../../core/theme/app_theme.dart';
import '../app_strings.dart';
import '../feature.dart';
import 'home_screen.dart';
import 'more_screen.dart';
import 'shell_nav.dart';

/// The navigation of the current workspace.
final shellNavProvider = Provider<ShellNav>(
  (ref) => ShellNav.from(ref.watch(capabilitiesProvider).value, ref.watch(featuresProvider)),
);

/// The label of a destination: "Home" for the shell's own screen, else the feature's `nav.<key>` string.
String destinationLabel(BuildContext context, ShellDestination destination) =>
    destination.isHome ? context.t('shell.home') : context.t('nav.${destination.key}');

/// The screen of a destination.
Widget destinationScreen(BuildContext context, WidgetRef ref, ShellDestination destination) {
  if (destination.isHome) return const HomeScreen();
  final builder = ref.read(featuresProvider).screen(destination.key);
  return builder == null ? const SizedBox.shrink() : builder(context);
}

/// The signed-in app: the screens of the bottom bar, with the bar under them. The bar shows the first four `nav`
/// entries from the capabilities plus "More" (docs/04 §6).
class ShellScreen extends ConsumerStatefulWidget {
  const ShellScreen({super.key});

  @override
  ConsumerState<ShellScreen> createState() => _ShellScreenState();
}

class _ShellScreenState extends ConsumerState<ShellScreen> {
  /// The key of the destination in front, or [_moreKey].
  String? _selected;

  /// Tabs are built when first opened and then kept, so a tab keeps its scroll position and its data.
  final _opened = <String>{};

  static const _moreKey = '\u0000more';

  @override
  Widget build(BuildContext context) {
    // Another workspace is another app: start again from its first tab.
    ref.listen(currentWorkspaceIdProvider, (previous, next) {
      if (previous != next) {
        setState(() {
          _selected = null;
          _opened.clear();
        });
      }
    });

    final nav = ref.watch(shellNavProvider);
    final keys = [for (final destination in nav.bar) destination.key, _moreKey];
    final selected = keys.contains(_selected) ? _selected! : keys.first;
    _opened
      ..retainAll(keys)
      ..add(selected);

    return Scaffold(
      body: IndexedStack(
        index: keys.indexOf(selected),
        children: [
          for (final destination in nav.bar)
            _opened.contains(destination.key)
                ? KeyedSubtree(
                    key: ValueKey('tab-${destination.key}'),
                    child: destinationScreen(context, ref, destination),
                  )
                : const SizedBox.shrink(),
          _opened.contains(_moreKey) ? const MoreScreen() : const SizedBox.shrink(),
        ],
      ),
      bottomNavigationBar: _BottomBar(
        items: [
          for (final destination in nav.bar)
            _BarItem(
              key: destination.key,
              label: destinationLabel(context, destination),
              icon: ref.watch(featuresProvider).icon(destination.icon),
            ),
          _BarItem(key: _moreKey, label: context.t('shell.more'), icon: LucideIcons.ellipsis),
        ],
        selected: selected,
        onSelected: (key) => setState(() => _selected = key),
      ),
    );
  }
}

class _BarItem {
  const _BarItem({required this.key, required this.label, required this.icon});

  final String key;
  final String label;
  final IconData icon;
}

/// The bottom bar of the design system: icon over label, the active entry in `primary`, a `line` on top, no shadow.
class _BottomBar extends StatelessWidget {
  const _BottomBar({required this.items, required this.selected, required this.onSelected});

  final List<_BarItem> items;
  final String selected;
  final ValueChanged<String> onSelected;

  @override
  Widget build(BuildContext context) {
    return DecoratedBox(
      decoration: const BoxDecoration(
        color: AppColors.ground,
        border: Border(top: BorderSide(color: AppColors.line)),
      ),
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.xs, vertical: 6),
          child: Row(
            children: [
              for (final item in items)
                Expanded(
                  child: Semantics(
                    selected: item.key == selected,
                    button: true,
                    child: InkWell(
                      key: ValueKey('nav-${item.key}'),
                      borderRadius: BorderRadius.circular(AppRadius.nav),
                      onTap: () => onSelected(item.key),
                      child: ConstrainedBox(
                        constraints: const BoxConstraints(minHeight: 56),
                        child: Column(
                          // As high as its content: the bar must not take the height of the screen.
                          mainAxisSize: MainAxisSize.min,
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: [
                            Icon(item.icon, color: item.key == selected ? AppColors.primary : AppColors.muted),
                            const SizedBox(height: 2),
                            // Five words share the width of a phone. They keep their size when the phone's text is
                            // enlarged, and a long one shrinks to fit instead of being cut.
                            FittedBox(
                              fit: BoxFit.scaleDown,
                              child: Text(
                                item.label,
                                style: item.key == selected ? AppText.navLabelActive : AppText.navLabel,
                                maxLines: 1,
                                textScaler: TextScaler.noScaling,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
