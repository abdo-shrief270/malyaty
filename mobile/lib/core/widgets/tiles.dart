import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';

/// A stat tile (design system §6): a caption label over a figure, on `surface`. Two per row on a phone.
class StatTile extends StatelessWidget {
  const StatTile({super.key, required this.label, required this.child, this.onTap});

  final String label;

  /// The figure: a `MoneyText` with `AppText.statFigure`, or a plain count.
  final Widget child;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.tile),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(label, style: AppText.caption, maxLines: 1, overflow: TextOverflow.ellipsis),
              child,
            ],
          ),
        ),
      ),
    );
  }
}

/// An action tile (design system §6): an icon over a word. The first of a row is [primary] (`primary` fill, white
/// text); the others are `primary-soft` with `primary-strong` text. Never an icon alone.
class ActionTile extends StatelessWidget {
  const ActionTile({
    super.key,
    required this.icon,
    required this.label,
    required this.onPressed,
    this.primary = false,
  });

  final IconData icon;
  final String label;
  final VoidCallback onPressed;
  final bool primary;

  @override
  Widget build(BuildContext context) {
    final foreground = primary ? AppColors.onPrimary : AppColors.primaryStrong;
    return Material(
      color: primary ? AppColors.primary : AppColors.primarySoft,
      borderRadius: BorderRadius.circular(AppRadius.card),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onPressed,
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: AppSpacing.actionTileMinHeight),
          child: Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.sm, vertical: AppSpacing.lg),
            child: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(icon, color: foreground),
                const SizedBox(height: AppSpacing.sm),
                Text(
                  label,
                  style: AppText.button.copyWith(color: foreground),
                  textAlign: TextAlign.center,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// A section title with an optional link at the end ("See all").
class SectionTitle extends StatelessWidget {
  const SectionTitle({super.key, required this.title, this.actionLabel, this.onAction});

  final String title;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        Expanded(
          child: Semantics(header: true, child: Text(title, style: AppText.sectionTitle)),
        ),
        if (actionLabel != null && onAction != null)
          TextButton(
            onPressed: onAction,
            child: Text(actionLabel!, style: AppText.body.copyWith(color: AppColors.primary)),
          ),
      ],
    );
  }
}

/// A status as a word (design system §6): `attention`, `positive` or `danger`, caption size, weight 600.
class StatusText extends StatelessWidget {
  const StatusText(this.text, {super.key, this.color = AppColors.attention});

  final String text;
  final Color color;

  @override
  Widget build(BuildContext context) => Text(text, style: AppText.status.copyWith(color: color));
}

/// A person's initial on `primary-soft`.
class InitialsAvatar extends StatelessWidget {
  const InitialsAvatar({super.key, required this.name, this.size = 40});

  final String name;
  final double size;

  @override
  Widget build(BuildContext context) {
    final trimmed = name.trim();
    return ExcludeSemantics(
      child: Container(
        width: size,
        height: size,
        alignment: Alignment.center,
        decoration: const BoxDecoration(color: AppColors.primarySoft, shape: BoxShape.circle),
        child: Text(
          trimmed.isEmpty ? '?' : trimmed.characters.first.toUpperCase(),
          style: AppText.button.copyWith(color: AppColors.primaryStrong),
        ),
      ),
    );
  }
}

/// A notice inside a page: a sentence on `primary-soft`, optionally with one action under it.
class NoticeCard extends StatelessWidget {
  const NoticeCard({super.key, required this.message, this.icon, this.actionLabel, this.onAction});

  final String message;
  final IconData? icon;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
      decoration: BoxDecoration(color: AppColors.primarySoft, borderRadius: BorderRadius.circular(AppRadius.tile)),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (icon != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: AppSpacing.md, top: 2),
              child: Icon(icon, color: AppColors.primaryStrong, size: 20),
            ),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(message, style: AppText.body.copyWith(color: AppColors.primaryStrong)),
                if (actionLabel != null && onAction != null)
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: TextButton(
                      onPressed: onAction,
                      style: TextButton.styleFrom(
                        foregroundColor: AppColors.primaryStrong,
                        padding: EdgeInsetsDirectional.zero,
                      ),
                      child: Text(actionLabel!),
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
