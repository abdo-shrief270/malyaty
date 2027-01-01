import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show isolate;
import '../../transactions/transactions_feature.dart' show RoundIcon;
import '../domain/budget.dart';
import '../domain/plan_month.dart';
import 'budgets_providers.dart';
import 'parts.dart';
import 'project_limit_form_screen.dart';

/// The limits of projects in a month. They work beside every way to plan. What somebody may do with one is in its `can`.
class ProjectLimits extends ConsumerWidget {
  const ProjectLimits(this.plan, {super.key, required this.now, required this.onShow});

  final MonthPlan plan;
  final String now;

  /// A limit that was just set begins in a later month: go there.
  final ValueChanged<String> onShow;

  Future<void> _add(BuildContext context) async {
    final added = await addProjectLimit(context, currency: plan.expense.currency, now: now);
    if (added == null || !added.isTotal || !context.mounted) return;
    // One for other days than those on the screen would seem to be lost.
    final (from, to) = (monthOf(added.startsOn), monthOf(added.endsOn ?? added.startsOn));
    final isLater = from.compareTo(plan.month) > 0;
    if (!isLater && to.compareTo(plan.month) >= 0) return;
    final month = isLater ? from : to;
    if (month.compareTo(addMonths(now, monthsAhead)) <= 0) onShow(month);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final limits = plan.projects;
    // A change counts from the month that runs on, so an earlier one is only there to look at.
    final isPast = plan.month.compareTo(now) < 0;
    final canAdd = !isPast && ref.watch(canProvider('budgets.create'));
    if (limits.isEmpty && !canAdd) return const SizedBox.shrink();
    final names = {for (final item in limits) item.budget.scopeId: projectNameOf(ref, item.budget.scopeId)};
    final isAhead = plan.month.compareTo(now) > 0;

    Widget row(BudgetMonth item) {
      final (:budget, :usage) = item;
      final found = names[budget.scopeId]!;
      final name = found.name ?? (found.isLoading ? '…' : context.t('budgets.projects.unnamed'));
      final days = budget.isTotal ? (from: budget.startsOn, to: budget.endsOn ?? budget.startsOn) : daysOf(plan.month);
      final mayOpen = !isPast && (budget.canUpdate || budget.canDelete);
      return UsageRow(
        key: ValueKey('project-limit-${budget.id}'),
        icon: const RoundIcon(LucideIcons.folder),
        name: name,
        usage: usage,
        note: budget.isTotal
            ? context.t('budgets.projects.days', {
                'from': formatIsoDay(context.strings, days.from),
                'to': formatIsoDay(context.strings, days.to),
              })
            : context.t('budgets.projects.periods.monthly'),
        onTap: isAhead ? null : spentLink(context, ref, days, project: (id: budget.scopeId, name: name)),
        trailing: mayOpen
            ? AppIconButton(
                key: ValueKey('project-limit-open-${budget.id}'),
                icon: LucideIcons.pencil,
                label: context.t('budgets.projects.change', {'name': isolate(name)}),
                onPressed: () => unawaited(changeProjectLimit(context, budget, month: plan.month, name: name)),
              )
            : null,
      );
    }

    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
      child: PlanCard(
        key: const Key('project-limits'),
        title: context.t('budgets.projects.title'),
        children: [
          if (limits.isEmpty)
            PlanInset(
              child: Text(context.t('budgets.projects.empty'), style: AppText.body.copyWith(color: AppColors.muted)),
            ),
          for (final (at, item) in limits.indexed) ...[if (at > 0) const PlanInset(child: Divider()), row(item)],
          if (names.values.any((name) => name.failed))
            PlanInset(
              child: Padding(
                padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.sm),
                child: Text(context.t('budgets.projects.names_failed'), style: AppText.caption),
              ),
            ),
          if (canAdd)
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(
                AppSpacing.cardPadding,
                AppSpacing.md,
                AppSpacing.cardPadding,
                AppSpacing.xs,
              ),
              child: AppButton(
                key: const Key('project-limit-add'),
                label: context.t('budgets.projects.add_title'),
                kind: AppButtonKind.secondary,
                icon: LucideIcons.plus,
                onPressed: () => unawaited(_add(context)),
              ),
            ),
        ],
      ),
    );
  }
}
