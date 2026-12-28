import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../app/app_strings.dart';
import '../theme/app_theme.dart';
import 'app_button.dart';
import 'failure_message.dart';
import 'tiles.dart';

/// The empty state of a screen or a section (design system §6): one sentence and, when there is something to do,
/// one action tile.
class EmptyState extends StatelessWidget {
  const EmptyState({super.key, required this.message, this.actionLabel, this.actionIcon, this.onAction});

  final String message;
  final String? actionLabel;
  final IconData? actionIcon;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.xl),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(message, style: AppText.body.copyWith(color: AppColors.muted)),
          if (actionLabel != null && onAction != null) ...[
            const SizedBox(height: AppSpacing.lg),
            SizedBox(
              width: 160,
              child: ActionTile(
                icon: actionIcon ?? LucideIcons.plus,
                label: actionLabel!,
                primary: true,
                onPressed: onAction!,
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// The error state: one sentence in `ink` and a secondary "Try again" button.
class ErrorState extends StatelessWidget {
  const ErrorState({super.key, required this.message, this.onRetry});

  /// Builds the sentence from whatever was thrown (an `ApiFailure` or anything else).
  ErrorState.of(BuildContext context, Object error, {super.key, this.onRetry})
    : message = failureMessage(AppStrings.of(context), error);

  final String message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.xl),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(message, style: AppText.body),
          if (onRetry != null) ...[
            const SizedBox(height: AppSpacing.lg),
            AppButton(
              label: context.t('common.try_again'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.refreshCw,
              expand: false,
              onPressed: onRetry,
            ),
          ],
        ],
      ),
    );
  }
}

/// The loading state: `surface` blocks in the shape of the content. They do not animate, so a slow connection does
/// not make the screen restless.
class LoadingBlocks extends StatelessWidget {
  const LoadingBlocks({super.key, this.rows = 3, this.rowHeight = AppSpacing.rowMinHeight});

  /// The shape of a list card with [rows] rows.
  final int rows;
  final double rowHeight;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: context.t('common.loading'),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          for (var i = 0; i < rows; i++)
            Padding(
              padding: EdgeInsetsDirectional.only(top: i == 0 ? 0 : AppSpacing.sm),
              child: SkeletonBlock(height: rowHeight),
            ),
        ],
      ),
    );
  }
}

class SkeletonBlock extends StatelessWidget {
  const SkeletonBlock({super.key, this.height = 20, this.width = double.infinity, this.radius = AppRadius.tile});

  final double height;
  final double width;
  final double radius;

  @override
  Widget build(BuildContext context) {
    return Container(
      height: height,
      width: width,
      decoration: BoxDecoration(color: AppColors.surface, borderRadius: BorderRadius.circular(radius)),
    );
  }
}

/// Shows an [AsyncValue] with the three states every screen needs: loading blocks, the error sentence with
/// "Try again", and the content. While a refresh runs, the last content stays on screen.
class AsyncBody<T> extends StatelessWidget {
  const AsyncBody({super.key, required this.value, required this.builder, this.onRetry, this.loading});

  final AsyncValue<T> value;
  final Widget Function(BuildContext context, T data) builder;
  final VoidCallback? onRetry;
  final Widget? loading;

  @override
  Widget build(BuildContext context) {
    // Loading again because something it depends on changed, such as the workspace: the last answer belongs to
    // another question and is not shown. A refresh of the same question keeps it on the screen.
    if (value.isReloading) return loading ?? const LoadingBlocks();
    if (value.hasValue) return builder(context, value.requireValue);
    if (value.hasError) return ErrorState.of(context, value.error!, onRetry: onRetry);
    return loading ?? const LoadingBlocks();
  }
}
