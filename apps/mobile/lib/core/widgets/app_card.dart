import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';
import 'app_button.dart';

/// A card: a `surface` fill on the `ground`, radius 22, no border and no shadow (design system §4).
class AppCard extends StatelessWidget {
  const AppCard({
    super.key,
    required this.child,
    this.padding = const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
  });

  final Widget child;
  final EdgeInsetsGeometry padding;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: padding,
      decoration: BoxDecoration(color: AppColors.surface, borderRadius: BorderRadius.circular(AppRadius.card)),
      child: OnSurface(child: child),
    );
  }
}

/// A card of rows separated by a 1px `line`.
class AppListCard extends StatelessWidget {
  const AppListCard({super.key, required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.card),
      clipBehavior: Clip.antiAlias,
      child: OnSurface(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            for (var i = 0; i < children.length; i++) ...[
              if (i > 0)
                const Padding(
                  padding: EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding),
                  child: Divider(),
                ),
              children[i],
            ],
          ],
        ),
      ),
    );
  }
}

/// One row of a list card: a title, a caption under it, and something at the end (an amount, a switch, a chevron).
/// At least 68 high, so it is easy to hit.
class AppListRow extends StatelessWidget {
  const AppListRow({
    super.key,
    required this.title,
    this.caption,
    this.status,
    this.statusColor = AppColors.attention,
    this.leading,
    this.trailing,
    this.onTap,
    this.faded = false,
    this.chevron = false,
  });

  final String title;
  final String? caption;

  /// A status word under the title ("invited", "suspended"). Colour never carries the meaning alone.
  final String? status;
  final Color statusColor;
  final Widget? leading;
  final Widget? trailing;
  final VoidCallback? onTap;

  /// Shown in `muted`: something that is not on yet.
  final bool faded;

  /// A chevron at the end, for a row that opens another screen.
  final bool chevron;

  @override
  Widget build(BuildContext context) {
    final row = ConstrainedBox(
      constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
      child: Padding(
        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
        child: Row(
          children: [
            if (leading != null)
              Padding(
                padding: const EdgeInsetsDirectional.only(end: AppSpacing.md),
                child: leading,
              ),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(title, style: faded ? AppText.rowTitle.copyWith(color: AppColors.muted) : AppText.rowTitle),
                  if (caption != null) Text(caption!, style: AppText.caption),
                  if (status != null) Text(status!, style: AppText.status.copyWith(color: statusColor)),
                ],
              ),
            ),
            if (trailing != null)
              Padding(
                padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                child: trailing,
              ),
            if (chevron)
              const Padding(
                padding: EdgeInsetsDirectional.only(start: AppSpacing.sm),
                // The `Dir` variant mirrors in Arabic, so it always points where the row leads.
                child: Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted),
              ),
          ],
        ),
      ),
    );
    return onTap == null ? row : InkWell(onTap: onTap, child: row);
  }
}

/// A row with a switch at the end.
class AppSwitchRow extends StatelessWidget {
  const AppSwitchRow({
    super.key,
    required this.title,
    required this.value,
    required this.onChanged,
    this.caption,
    this.status,
    this.statusColor = AppColors.attention,
  });

  final String title;
  final String? caption;
  final String? status;
  final Color statusColor;
  final bool value;

  /// Null shows the switch disabled.
  final ValueChanged<bool>? onChanged;

  @override
  Widget build(BuildContext context) {
    return MergeSemantics(
      child: AppListRow(
        title: title,
        caption: caption,
        status: status,
        statusColor: statusColor,
        onTap: onChanged == null ? null : () => onChanged!(!value),
        trailing: Switch(value: value, onChanged: onChanged),
      ),
    );
  }
}
