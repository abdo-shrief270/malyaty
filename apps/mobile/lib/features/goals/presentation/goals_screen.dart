import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show MoreButton, WorkFeed, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, LoadError, Loading, OfflineNotice, OwnerGuard, RoundIcon;
import '../domain/goal.dart';
import 'contribution_form_screen.dart';
import 'goal_form_screen.dart';
import 'goal_screen.dart';
import 'goals_providers.dart';
import 'parts.dart';

/// Opens the list of goals as a page. It needs `goals.view`.
Future<void> openGoals(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: GoalsScreen())));

Future<void> _openArchive(BuildContext context) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => const OwnerGuard(child: GoalsScreen(show: GoalShow.archived)),
  ),
);

/// The `goals` entry of the navigation: what is saved for, the nearest day first, and what each takes. The archived ones
/// have a page of their own.
class GoalsScreen extends ConsumerWidget {
  const GoalsScreen({super.key, this.show = GoalShow.current});

  final GoalShow show;

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) => _Goals(key: ValueKey(ref.watch(workOwnerProvider)), show: show);
}

class _Goals extends ConsumerWidget {
  const _Goals({super.key, required this.show});

  final GoalShow show;

  bool get _isArchive => show == GoalShow.archived;

  Future<void> _add(BuildContext context) async {
    final added = await addGoal(context);
    if (added != null && context.mounted) await openGoal(context, added.id);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final feed = ref.watch(goalFeedProvider(show));
    final title = context.t(_isArchive ? 'goals.archive.title' : 'nav.goals');
    void retry() => ref.invalidate(goalFeedLoaderProvider(show));
    if (!feed.hasValue && feed.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [LoadError(feed.error!, onRetry: retry)],
      );
    }
    final canAdd = !_isArchive && ref.watch(canProvider('goals.create'));
    return AppPage(
      title: title,
      actions: const [EyeAction()],
      onRefresh: () => ref.read(goalFeedLoaderProvider(show).notifier).refresh(),
      bottom: canAdd
          ? AppButton(
              key: const Key('goals-add'),
              label: context.t('goals.add'),
              icon: LucideIcons.plus,
              onPressed: () => _add(context),
            )
          : null,
      children: [
        Loading<WorkFeed<Goal>>(
          value: feed,
          onRetry: retry,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: retry),
              if (feed.items.isEmpty)
                EmptyState(
                  message: context.t(
                    _isArchive
                        ? 'goals.archive.empty'
                        : canAdd
                        ? 'goals.empty'
                        : 'goals.empty_viewer',
                  ),
                ),
              for (final (at, goal) in feed.items.indexed) ...[
                if (at > 0) const SectionGap(factor: 0.7),
                GoalCard(key: ValueKey('goal-${goal.id}'), goal: goal),
              ],
              MoreButton(feed: feed, onMore: ref.read(goalFeedLoaderProvider(show).notifier).loadMore),
              if (!_isArchive) ...[
                const SectionGap(),
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: AppButton(
                    key: const Key('goals-archive'),
                    label: context.t('goals.archive.title'),
                    kind: AppButtonKind.text,
                    icon: LucideIcons.archive,
                    expand: false,
                    onPressed: () => _openArchive(context),
                  ),
                ),
              ],
            ],
          ),
        ),
      ],
    );
  }
}

/// A goal in the list: how far it is, what gets there, and the way to put money aside for it.
class GoalCard extends ConsumerWidget {
  const GoalCard({super.key, required this.goal});

  final Goal goal;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Material(
    color: AppColors.surface,
    borderRadius: BorderRadius.circular(AppRadius.card),
    clipBehavior: Clip.antiAlias,
    child: OnSurface(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          MergeSemantics(
            child: InkWell(
              onTap: () => openGoal(context, goal.id),
              child: Padding(
                padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      spacing: AppSpacing.md,
                      children: [
                        const RoundIcon(LucideIcons.target),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(goal.name, style: AppText.sectionTitle),
                              Text(goalDay(context.strings, goal), style: AppText.caption),
                            ],
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: AppSpacing.md),
                    MoneyText(goal.saved, style: AppText.statFigure),
                    Text(
                      context.t('goals.of', {'amount': ref.watch(moneyFormatterProvider).format(goal.target)}),
                      style: AppText.caption,
                    ),
                    const SizedBox(height: AppSpacing.sm),
                    GoalProgress(goal),
                    const SizedBox(height: AppSpacing.sm),
                    GoalHint(goal),
                  ],
                ),
              ),
            ),
          ),
          if (goal.takesMoney)
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(
                AppSpacing.cardPadding,
                0,
                AppSpacing.cardPadding,
                AppSpacing.cardPadding,
              ),
              child: AppButton(
                key: ValueKey('put-aside-${goal.id}'),
                label: context.t('goals.put_aside'),
                kind: AppButtonKind.secondary,
                icon: LucideIcons.plus,
                onPressed: () => putAside(context, goal: goal),
              ),
            ),
        ],
      ),
    ),
  );
}
