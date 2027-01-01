import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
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

/// What to say about a write that failed after its form was left.
String leftWorkMessage(
  AppStrings strings,
  ApiFailure failure, {
  WorkTried tried = WorkTried.act,
  Map<String, String> codes = const {},
}) {
  final words = workFailureMessage(strings, failure, tried: tried, codes: codes);
  return isLost(failure) ? words : strings.t('leave.not_saved', {'reason': words});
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

/// The words above a part of a form.
class FieldLabel extends StatelessWidget {
  const FieldLabel(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
    child: Text(
      text,
      style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
    ),
  );
}

/// How much of the whole is there, in percent. The words beside it say the same, so a screen reader skips it.
class WorkProgress extends StatelessWidget {
  const WorkProgress(this.percent, {super.key, this.color = AppColors.positive});

  final int percent;
  final Color color;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: ClipRRect(
      borderRadius: BorderRadius.circular(AppRadius.pill),
      child: LinearProgressIndicator(value: percent / 100, minHeight: 8, color: color, backgroundColor: AppColors.line),
    ),
  );
}

/// What a total in the base currency holds: that other currencies are in it at today's rates, and which are missing.
class ConversionNote extends ConsumerWidget {
  const ConversionNote({super.key, required this.isConverted, required this.unconverted});

  final bool isConverted;
  final List<String> unconverted;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    mainAxisSize: MainAxisSize.min,
    children: [
      if (isConverted) Text(context.t('balance.converted'), style: AppText.caption),
      if (unconverted.isNotEmpty)
        StatusText(
          context.t('balance.unconverted', {
            'currencies': unconverted
                .map(ref.watch(moneyFormatterProvider).currencyLabel)
                .join(context.t('common.list_separator')),
          }),
        ),
    ],
  );
}

/// Tiles two in a row, or one under the other where the words would not fit beside each other.
class TileGrid extends StatelessWidget {
  const TileGrid({super.key, required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, constraints) {
      const gap = SizedBox.square(dimension: AppSpacing.md);
      final beside = constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) >= 300;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (beside)
            for (var at = 0; at < children.length; at += 2) ...[
              if (at > 0) gap,
              IntrinsicHeight(
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Expanded(child: children[at]),
                    if (at + 1 < children.length) ...[gap, Expanded(child: children[at + 1])],
                  ],
                ),
              ),
            ]
          else
            for (final (at, child) in children.indexed) ...[if (at > 0) gap, child],
        ],
      );
    },
  );
}
