import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';

/// A pushed screen: a title bar with a back button, and a scrolling body inside the page gutter. [bottom] stays
/// pinned above the keyboard (the screen's main button).
class AppPage extends StatelessWidget {
  const AppPage({super.key, required this.title, required this.children, this.actions, this.bottom, this.onRefresh});

  final String title;
  final List<Widget> children;
  final List<Widget>? actions;
  final Widget? bottom;

  /// Pull to refresh, for screens that show something fetched.
  final Future<void> Function()? onRefresh;

  @override
  Widget build(BuildContext context) {
    Widget body = ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsetsDirectional.fromSTEB(
        AppSpacing.gutter,
        AppSpacing.sm,
        AppSpacing.gutter,
        AppSpacing.xl,
      ),
      children: children,
    );
    if (onRefresh != null) body = RefreshIndicator(onRefresh: onRefresh!, child: body);

    return Scaffold(
      appBar: AppBar(title: Text(title), actions: actions),
      body: SafeArea(
        child: Column(
          children: [
            Expanded(child: body),
            if (bottom != null)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(
                  AppSpacing.gutter,
                  AppSpacing.sm,
                  AppSpacing.gutter,
                  AppSpacing.lg,
                ),
                child: bottom,
              ),
          ],
        ),
      ),
    );
  }
}

/// The vertical gap between two sections of a page.
class SectionGap extends StatelessWidget {
  const SectionGap({super.key, this.factor = 1});

  final double factor;

  @override
  Widget build(BuildContext context) => SizedBox(height: AppSpacing.section * factor);
}
