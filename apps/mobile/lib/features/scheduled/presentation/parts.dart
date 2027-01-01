import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon;
import '../../transactions/transactions_feature.dart' show Feed, PrivateNote, RecordRow, RoundIcon, isLost;
import '../domain/scheduled_item.dart';
import 'plan_parts.dart';

/// [text] as one piece with its own direction: a name in Latin letters would otherwise break an Arabic sentence.
String isolated(String text) => '\u2068$text\u2069';

/// "Every month", "Every 3 weeks".
String rhythmWords(AppStrings strings, Rhythm rhythm) => strings.t(
  'scheduled.rhythm.${rhythm.frequency.name}.${countedForm(strings.languageCode, rhythm.interval)}',
  {'count': rhythm.interval},
);

/// "Every month · next on 1 January 2027". Of what is paid in parts how far it is stands for how often it comes.
String planWords(AppStrings strings, MoneyFormatter formatter, ScheduledItem item) => [
  if (item.plan case final plan?) ...[
    progressWords(strings, item),
    if (plan.left.amount > 0) leftWords(strings, formatter, plan),
    ?turnWords(strings, plan),
  ] else
    rhythmWords(strings, item.schedule.rhythm),
  if (item.isActive && item.nextOn != null) strings.t('scheduled.next', {'date': formatIsoDay(strings, item.nextOn!)}),
].join(' · ');

/// Whether somebody may add what repeats: what is recorded of it are transactions.
final canAddScheduledProvider = Provider<bool>(
  (ref) => ref.watch(canProvider('scheduled.create')) && ref.watch(canProvider('transactions.create')),
);

/// The sentence for a write that failed.
String scheduledFailureMessage(AppStrings strings, Object error) {
  if (isLost(error)) return strings.t('transactions.error.maybe_done');
  // A field no form shows by itself: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  return failureMessage(strings, error);
}

/// [scheduledFailureMessage] for [error] over a button.
class ScheduledError extends StatelessWidget {
  const ScheduledError(this.error, {super.key});

  final Object? error;

  @override
  Widget build(BuildContext context) => error == null
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
          child: Semantics(
            liveRegion: true,
            child: Text(
              scheduledFailureMessage(context.strings, error!),
              key: const Key('form-error'),
              style: AppText.body.copyWith(color: AppColors.danger),
            ),
          ),
        );
}

/// The button that brings the next page of [feed], and why the last try failed.
class MoreButton extends StatelessWidget {
  const MoreButton({super.key, required this.feed, required this.onMore});

  final Feed<Object?> feed;
  final VoidCallback onMore;

  @override
  Widget build(BuildContext context) {
    if (feed.nextCursor == null) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (feed.moreError case final error?)
            Padding(
              padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
              child: Text(
                failureMessage(context.strings, error),
                style: AppText.body.copyWith(color: AppColors.danger),
              ),
            ),
          AppButton(
            label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
            kind: AppButtonKind.secondary,
            loading: feed.loadingMore,
            onPressed: onMore,
          ),
        ],
      ),
    );
  }
}

/// An amount that comes again: with "about" when it is only the usual one, and a `+` when it comes in. [faded] for one
/// that does not count.
class PlannedFigure extends StatelessWidget {
  const PlannedFigure(
    this.amount, {
    super.key,
    required this.direction,
    required this.isGuess,
    this.faded = false,
    this.style = AppText.rowAmount,
  });

  final Money amount;
  final FlowDirection direction;
  final bool isGuess;
  final bool faded;
  final TextStyle style;

  @override
  Widget build(BuildContext context) {
    final figure = MoneyText(
      amount,
      style: faded ? style.copyWith(color: AppColors.muted) : style,
      sign: direction.isIncoming && !faded ? MoneySign.incoming : MoneySign.none,
    );
    if (!isGuess) return figure;
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(context.t('scheduled.about'), style: AppText.caption),
        const SizedBox(width: 6),
        Flexible(child: figure),
      ],
    );
  }
}

/// One thing that repeats, in the list: what, how often, when it comes next, and the amount of each time.
class ScheduledRow extends ConsumerWidget {
  const ScheduledRow({super.key, required this.item, required this.onTap});

  final ScheduledItem item;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) => RecordRow(
    leading: switch (item.category) {
      final category? => CategoryIcon(icon: category.icon, color: category.color, faded: !item.isActive),
      null => const RoundIcon(LucideIcons.calendarClock, color: AppColors.muted),
    },
    title: item.title,
    faded: !item.isActive,
    onTap: onTap,
    amount: PlannedFigure(item.amount, direction: item.direction, isGuess: item.isEstimate, faded: !item.isActive),
    lines: [
      Text(
        '${planWords(context.strings, ref.watch(moneyFormatterProvider), item)} · ${isolated(item.account.name)}',
        style: AppText.caption,
      ),
      if (!item.isActive)
        StatusText(
          context.t('scheduled.statuses.${item.status.name}'),
          color: item.status == ScheduledStatus.paused ? AppColors.attention : AppColors.muted,
        ),
      if (item.isPrivate) const PrivateNote(),
    ],
  );
}

/// One of a few answers under each other, with a hint for each: only one can be chosen.
class ChoiceRow extends StatelessWidget {
  const ChoiceRow({super.key, required this.title, required this.selected, required this.onTap, this.hint});

  final String title;
  final String? hint;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
    child: Semantics(
      inMutuallyExclusiveGroup: true,
      checked: selected,
      child: Material(
        color: selected ? AppColors.primarySoft : AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.field),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: onTap,
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: AppSpacing.touchPrimary),
            child: Padding(
              padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: AppSpacing.sm),
              child: Row(
                children: [
                  Icon(
                    selected ? LucideIcons.circleDot : LucideIcons.circle,
                    size: 20,
                    color: selected ? AppColors.primary : AppColors.muted,
                  ),
                  const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(title, style: AppText.rowTitle),
                        if (hint != null) Text(hint!, style: AppText.caption),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    ),
  );
}

/// The words above a part of a form.
class PartLabel extends StatelessWidget {
  const PartLabel(this.text, {super.key});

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
