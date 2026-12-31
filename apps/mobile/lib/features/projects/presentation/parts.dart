import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show isLost;
import 'work_loading.dart';

/// What was tried when something failed: a lost answer means something else for each.
enum WorkTried { load, addProject, addStage, save, act }

/// The sentence for [error], in a project or in what stands on it. Another feature about work hands in its own [codes].
String workFailureMessage(
  AppStrings strings,
  Object error, {
  WorkTried tried = WorkTried.act,
  Map<String, String> codes = const {},
}) {
  if (isLost(error) && tried != WorkTried.load) {
    return strings.t(switch (tried) {
      WorkTried.addProject => 'projects.unsure.new',
      WorkTried.addStage => 'projects.stage.unsure_new',
      WorkTried.save => 'projects.unsure.change',
      _ => 'projects.unsure.act',
    });
  }
  // A field no form shows by itself: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  final code = error is ApiFailure ? error.code : '';
  final key =
      codes[code] ??
      switch (code) {
        'project_in_use' => 'projects.error.in_use',
        'project_is_billed' => 'projects.error.is_billed',
        'milestone_on_invoice' => 'projects.error.stage_on_invoice',
        'milestone_is_fixed' => 'projects.error.stage_is_fixed',
        'milestone_not_planned' => 'projects.error.stage_not_planned',
        'milestone_not_due' => 'projects.error.stage_not_due',
        'due_has_payments' => 'projects.error.stage_has_payments',
        'idempotency_in_progress' => 'projects.error.in_progress',
        'idempotency_key_reused' => 'projects.unsure.act',
        _ => null,
      };
  return key == null ? failureMessage(strings, error) : strings.t(key);
}

/// The sentence under a form or a list for [error]. Nothing when it is null.
class WorkError extends StatelessWidget {
  const WorkError(this.error, {super.key, this.fields = const [], this.tried = WorkTried.act, this.codes = const {}});

  final Object? error;

  /// What the form says at its own fields.
  final List<String> fields;
  final WorkTried tried;
  final Map<String, String> codes;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    final atField = error is ValidationFailure && error.fields.keys.any((key) => fields.contains(key.split('.').first));
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          // The field may be out of sight.
          atField
              ? context.t('error.validation')
              : workFailureMessage(context.strings, error, tried: tried, codes: codes),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}

/// The next page of a list, or trying it again after it did not come.
class MoreButton extends StatelessWidget {
  const MoreButton({super.key, required this.feed, required this.onMore});

  final WorkFeed<Object?> feed;
  final VoidCallback onMore;

  @override
  Widget build(BuildContext context) => feed.nextCursor == null
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.lg),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              WorkError(feed.moreError, tried: WorkTried.load),
              AppButton(
                key: const Key('feed-more'),
                label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
                kind: AppButtonKind.secondary,
                loading: feed.loadingMore,
                onPressed: onMore,
              ),
            ],
          ),
        );
}

/// The tick at the row that is chosen.
class ChosenMark extends StatelessWidget {
  const ChosenMark({super.key});

  @override
  Widget build(BuildContext context) => Semantics(
    label: context.t('common.selected'),
    child: const Icon(LucideIcons.check, color: AppColors.primary),
  );
}
