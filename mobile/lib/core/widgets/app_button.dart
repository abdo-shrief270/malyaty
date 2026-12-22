import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';

enum AppButtonKind {
  /// `primary` fill, white text: the one main action of a screen.
  primary,

  /// `ground` fill, `line` border, `ink` text.
  secondary,

  /// A secondary button in `danger`: remove, revoke, sign out everywhere.
  danger,

  /// Text only, in `primary`: a link-like action.
  text,
}

/// The app's button (design system §6): a word, optionally with an icon before it, 48 high. While [loading] it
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
            child: Icon(icon, size: 20),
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

/// A round 48 icon button on `surface` (the bell and the eye of the home header). [label] is read by screen readers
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
      icon: Icon(icon),
      style: IconButton.styleFrom(
        backgroundColor: AppColors.surface,
        foregroundColor: AppColors.ink,
        fixedSize: const Size.square(AppSpacing.iconButton),
        shape: const CircleBorder(),
      ),
    );
  }
}
