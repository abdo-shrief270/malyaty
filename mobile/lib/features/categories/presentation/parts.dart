import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';

/// A choice of two or three words side by side: expense or income. Enlarged text shrinks to fit its part rather than
/// breaking a word in two.
class Segments<T> extends StatelessWidget {
  const Segments({super.key, required this.options, required this.selected, required this.onChanged});

  /// Each value with its words. The key of a part is `segment-<value>`.
  final Map<T, String> options;
  final T selected;
  final ValueChanged<T> onChanged;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.button),
      clipBehavior: Clip.antiAlias,
      child: Padding(
        padding: const EdgeInsetsDirectional.all(AppSpacing.xs),
        child: Row(
          children: [
            for (final MapEntry(key: value, value: label) in options.entries)
              Expanded(
                child: Semantics(
                  button: true,
                  selected: value == selected,
                  inMutuallyExclusiveGroup: true,
                  child: Material(
                    color: value == selected ? AppColors.primarySoft : AppColors.surface,
                    borderRadius: BorderRadius.circular(AppRadius.nav),
                    clipBehavior: Clip.antiAlias,
                    child: InkWell(
                      key: ValueKey('segment-${value is Enum ? value.name : value}'),
                      onTap: () => onChanged(value),
                      child: Container(
                        constraints: const BoxConstraints(minHeight: AppSpacing.touch),
                        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.xs),
                        alignment: Alignment.center,
                        child: FittedBox(
                          fit: BoxFit.scaleDown,
                          child: Text(
                            label,
                            maxLines: 1,
                            style: AppText.button.copyWith(
                              color: value == selected ? AppColors.primaryStrong : AppColors.muted,
                            ),
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// The sentence under a form for [error], in the feature's own words where the API's one line needs more. Shows
/// nothing when one of the form's [fields] says it already.
class CategoryError extends StatelessWidget {
  const CategoryError(this.error, {super.key, this.fields = const [], this.deleting = false, this.adding = false});

  final Object? error;
  final List<String> fields;

  /// `category_in_use` means another thing when deleting than when saving.
  final bool deleting;

  /// A new one was sent. After a lost answer it may be there already, and a second try would add it twice.
  final bool adding;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    if (error is ValidationFailure && error.fields.keys.any(fields.contains)) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          categoryFailureMessage(context.strings, error, deleting: deleting, adding: adding),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}

String categoryFailureMessage(AppStrings strings, Object error, {bool deleting = false, bool adding = false}) {
  if (adding && (error is NetworkFailure || error is ServerFailure)) {
    return strings.t('categories.error.maybe_added');
  }
  // A field no form shows by itself, such as the icon: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  return switch (error is ApiFailure ? error.code : '') {
    'category_has_children' => strings.t('categories.error.has_children'),
    'category_in_use' => strings.t(deleting ? 'categories.error.in_use' : 'categories.error.kind_in_use'),
    'category_parent_archived' => strings.t('categories.error.parent_archived'),
    'category_limit_reached' => strings.t('categories.error.limit', {
      'limit': (error as ApiFailure).details['limit'] ?? 500,
    }),
    'system_category_is_fixed' => strings.t('categories.error.system_fixed'),
    _ => failureMessage(strings, error),
  };
}

/// [AsyncBody]'s error, but without "Try again" for a refusal: asking once more brings the same answer.
class LoadError extends StatelessWidget {
  const LoadError(this.error, {super.key, required this.onRetry});

  final Object error;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) =>
      ErrorState.of(context, error, onRetry: error is ForbiddenFailure ? null : onRetry);
}

/// Shown above a list that comes from the phone because the API could not be reached.
class OfflineNotice extends StatelessWidget {
  const OfflineNotice({super.key});

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
    child: NoticeCard(message: context.t('home.offline')),
  );
}

/// The mark at the end of the row that is chosen now.
class ChosenMark extends StatelessWidget {
  const ChosenMark({super.key});

  @override
  Widget build(BuildContext context) => Semantics(
    label: context.t('common.selected'),
    child: const Icon(LucideIcons.check, color: AppColors.primary),
  );
}

/// A tall bottom sheet for a long list: the title and the search stay on top, [action] stays at the bottom, and
/// [body] scrolls between them. It moves above the keyboard.
class PickerSheet extends StatelessWidget {
  const PickerSheet({
    super.key,
    required this.title,
    required this.search,
    required this.onSearch,
    required this.body,
    this.action,
  });

  final String title;
  final TextEditingController search;
  final ValueChanged<String> onSearch;
  final Widget body;
  final Widget? action;

  static Future<T?> show<T>(BuildContext context, WidgetBuilder builder) =>
      showModalBottomSheet<T>(context: context, isScrollControlled: true, useSafeArea: true, builder: builder);

  @override
  Widget build(BuildContext context) {
    const gutter = AppSpacing.gutter;
    return Padding(
      padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.9,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
              child: Semantics(header: true, child: Text(title, style: AppText.sectionTitle)),
            ),
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.sm),
              child: AppTextField(
                key: const Key('picker-search'),
                controller: search,
                label: context.t('common.search'),
                textInputAction: TextInputAction.search,
                onChanged: onSearch,
              ),
            ),
            Expanded(child: body),
            if (action != null)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.lg),
                child: action,
              ),
          ],
        ),
      ),
    );
  }
}
