import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show Loading;
import '../domain/goal.dart';
import 'goal_form_screen.dart';
import 'goal_screen.dart';
import 'goals_providers.dart';
import 'goals_screen.dart';
import 'parts.dart';

/// The home widget `goals`: the ones whose day comes first, and what each month takes.
class GoalsWidget extends ConsumerWidget {
  const GoalsWidget({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(goalsWidgetProvider);
    // The API has nothing for it: the member may not see it any more.
    if (loaded.hasValue && loaded.value == null) return const SizedBox.shrink();
    // It holds the goals that still need money. Whether there are others is asked only when there are none of those.
    final isEmpty = loaded.value?.isEmpty ?? false;
    final current = isEmpty ? ref.watch(goalFeedProvider(GoalShow.current)) : null;
    final others = current?.value?.items ?? const <Goal>[];
    final allReached = others.isNotEmpty && others.every((goal) => goal.isReached);
    final hasSome = loaded.hasValue && (!isEmpty || others.isNotEmpty);
    final canAdd = ref.watch(canProvider('goals.create'));
    Future<void> add() async {
      final added = await addGoal(context);
      if (added != null && context.mounted) await openGoal(context, added.id);
    }

    return Column(
      key: const Key('goals-widget'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('goals.widget.title'),
          actionLabel: hasSome ? context.t('goals.see_all') : null,
          onAction: hasSome ? () => openGoals(context) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<List<Goal>?>(
          value: current != null && !current.hasValue && !current.hasError ? const AsyncLoading() : loaded,
          rows: 2,
          onRetry: () => ref.invalidate(goalsWidgetLoaderProvider),
          builder: (context, goals) => goals!.isEmpty
              ? EmptyState(
                  message: context.t(switch (allReached) {
                    true => canAdd ? 'goals.widget.reached' : 'goals.widget.reached_viewer',
                    false => canAdd ? 'goals.widget.empty' : 'goals.empty_viewer',
                  }),
                  actionLabel: canAdd ? context.t('goals.add') : null,
                  actionIcon: LucideIcons.plus,
                  onAction: canAdd ? add : null,
                )
              : AppListCard(children: [for (final goal in goals) _Row(goal, key: ValueKey('home-goal-${goal.id}'))]),
        ),
      ],
    );
  }
}

class _Row extends ConsumerWidget {
  const _Row(this.goal, {super.key});

  final Goal goal;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final format = ref.watch(moneyFormatterProvider).format;
    return MergeSemantics(
      child: InkWell(
        onTap: () => openGoal(context, goal.id),
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: 6,
            children: [
              Wrap(
                alignment: WrapAlignment.spaceBetween,
                crossAxisAlignment: WrapCrossAlignment.center,
                spacing: AppSpacing.md,
                children: [
                  Text(goal.name, style: AppText.rowTitle),
                  Text(
                    context.t('goals.saved_of', {'saved': format(goal.saved), 'amount': format(goal.target)}),
                    style: AppText.caption,
                  ),
                ],
              ),
              GoalProgress(goal),
              GoalHint(goal, style: AppText.caption),
            ],
          ),
        ),
      ),
    );
  }
}
