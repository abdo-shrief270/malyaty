import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';

enum AppButtonKind {
  /// `primary` fill, white text: the one main action of a screen.
  primary,

  /// A quiet fill without an outline (`surface` on the page, `ground` on a card), `ink` text.
  secondary,

  /// A secondary button in `danger`: remove, revoke, sign out everywhere.
  danger,

  /// Text only, in `primary`: a link-like action.
  text,
}

/// The app's button (design system §6): fully round, a word, optionally with an icon before it, 44 high. While [loading] it
/// shows a spinner and ignores taps, so a write cannot be sent twice.
class AppButton extends StatelessWidget {
  const AppButton({
    super.key,
    required this.label,
    required this.onPressed,
    this.kind = AppButtonKind.primary,
    this.icon,
    this.loading = false,
    this.expand = true,
  });

  final String label;
  final VoidCallback? onPressed;
  final AppButtonKind kind;
  final IconData? icon;
  final bool loading;

  /// Fills the available width (the default on a phone).
  final bool expand;

  @override
  Widget build(BuildContext context) {
    final onTap = loading ? null : onPressed;
    final foreground = switch (kind) {
      AppButtonKind.primary => AppColors.onPrimary,
      AppButtonKind.secondary => AppColors.ink,
      AppButtonKind.danger => AppColors.danger,
      AppButtonKind.text => AppColors.primary,
    };
    final child = Row(
      mainAxisSize: MainAxisSize.min,
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        if (loading)
          Padding(
            padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
            child: SizedBox.square(
              dimension: 18,
              child: CircularProgressIndicator(strokeWidth: 2, color: foreground.withValues(alpha: 0.7)),
            ),
          )
        else if (icon != null)
          Padding(
            padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
            child: Icon(icon, size: 17),
          ),
        Flexible(child: Text(label, textAlign: TextAlign.center)),
      ],
    );

    final Widget button = switch (kind) {
      AppButtonKind.primary => FilledButton(onPressed: onTap, child: child),
      AppButtonKind.secondary => OutlinedButton(onPressed: onTap, child: child),
      AppButtonKind.danger => OutlinedButton(
        onPressed: onTap,
        style: OutlinedButton.styleFrom(foregroundColor: AppColors.danger),
        child: child,
      ),
      AppButtonKind.text => TextButton(onPressed: onTap, child: child),
    };
    return expand ? SizedBox(width: double.infinity, child: button) : button;
  }
}

/// A round 40 icon button with a quiet fill (the bell and the eye of the home header). [label] is read by screen readers
/// and shown as a tooltip: an icon never stands alone without a name.
class AppIconButton extends StatelessWidget {
  const AppIconButton({super.key, required this.icon, required this.label, required this.onPressed});

  final IconData icon;
  final String label;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    return IconButton(
      onPressed: onPressed,
      tooltip: label,
      icon: Icon(icon, size: 20),
      style: IconButton.styleFrom(
        backgroundColor: OnSurface.quietFill(context),
        foregroundColor: AppColors.ink,
        fixedSize: const Size.square(AppSpacing.iconButton),
        shape: const CircleBorder(),
      ),
    );
  }
}

/// Marks what stands on a `surface` card: the quiet fill of secondary and icon buttons is `ground` there, as `surface`
/// on `surface` could not be seen.
class OnSurface extends StatelessWidget {
  const OnSurface({super.key, required this.child});

  final Widget child;

  static Color quietFill(BuildContext context) =>
      context.getInheritedWidgetOfExactType<_QuietFill>() == null ? AppColors.surface : AppColors.ground;

  @override
  Widget build(BuildContext context) {
    final style = OutlinedButtonTheme.of(context).style;
    return _QuietFill(
      child: OutlinedButtonTheme(
        data: OutlinedButtonThemeData(
          style: OutlinedButton.styleFrom(
            backgroundColor: AppColors.ground,
            disabledBackgroundColor: AppColors.ground,
          ).merge(style),
        ),
        child: child,
      ),
    );
  }
}

class _QuietFill extends InheritedWidget {
  const _QuietFill({required super.child});

  @override
  bool updateShouldNotify(_QuietFill oldWidget) => false;
}

/// Room around something that looks lower than a finger needs, such as a chip: a tap in it counts as well.
class TouchArea extends StatelessWidget {
  const TouchArea({super.key, required this.onTap, required this.child});

  final VoidCallback? onTap;

  /// Handles its own taps, and is [AppSpacing.chip] high or more.
  final Widget child;

  @override
  Widget build(BuildContext context) => GestureDetector(
    behavior: HitTestBehavior.opaque,
    excludeFromSemantics: true,
    onTap: onTap,
    child: Padding(
      padding: const EdgeInsetsDirectional.symmetric(vertical: (AppSpacing.touch - AppSpacing.chip) / 2),
      child: child,
    ),
  );
}
