import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show WorkProgress, counted, wholeUnits;
import '../../transactions/transactions_feature.dart' show Loading;
import '../domain/budget.dart';
import 'budgets_providers.dart';
import 'budgets_screen.dart';
import 'parts.dart';
import 'setup_screen.dart';

/// The home widget `budgets`: what may still be spent this month, and the parts of the plan that are closest to their
/// end.
class BudgetsWidget extends ConsumerWidget {
  const BudgetsWidget({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(budgetsWidgetProvider);
    // The API has nothing for it: the member may not see it any more.
    if (loaded.hasValue && loaded.value == null) return const SizedBox.shrink();
    final seesProjects = seesScope(ref, LimitScope.project);
    final seesCostCenters = seesScope(ref, LimitScope.costCenter);
    List<WidgetRow> rowsOf(WidgetPlan plan) => [
      for (final row in plan.rows)
        if (switch (row.type) {
          PlanRowType.project => seesProjects,
          PlanRowType.costCenter => seesCostCenters,
          _ => true,
        })
          row,
    ];
    bool isEmpty(WidgetPlan plan) => plan.mode == BudgetMode.none && rowsOf(plan).isEmpty;
    final hasPlan = loaded.value != null && !isEmpty(loaded.value!);
    final canPlan = ref.watch(canProvider('budgets.manage'));
    return Column(
      key: const Key('budgets-widget'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('budgets.widget.title'),
          actionLabel: hasPlan ? context.t('budgets.see_all') : null,
          onAction: hasPlan ? () => openBudgets(context) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<WidgetPlan?>(
          value: loaded,
          rows: 2,
          onRetry: () => ref.invalidate(budgetsWidgetLoaderProvider),
          builder: (context, plan) => isEmpty(plan!)
              ? EmptyState(
                  message: context.t(canPlan ? 'budgets.widget.empty' : 'budgets.empty_member'),
                  actionLabel: canPlan ? context.t('budgets.start') : null,
                  actionIcon: LucideIcons.gauge,
                  onAction: canPlan ? () => openBudgetSetup(context) : null,
                )
              : _Plan(plan, rows: rowsOf(plan)),
        ),
      ],
    );
  }
}

class _Plan extends ConsumerWidget {
  const _Plan(this.plan, {required this.rows});

  final WidgetPlan plan;

  /// Those the member may see.
  final List<WidgetRow> rows;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Material(
    color: AppColors.surface,
    borderRadius: BorderRadius.circular(AppRadius.card),
    clipBehavior: Clip.antiAlias,
    child: OnSurface(
      child: InkWell(
        onTap: () => openBudgets(context),
        child: Padding(
          padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: AppSpacing.md,
            children: [
              if (plan.total case final total?) _figure(context, ref, total),
              if (rows.isEmpty)
                Text(context.t('budgets.widget.no_rows'), style: AppText.body.copyWith(color: AppColors.muted)),
              for (final row in rows) _Row(row, key: ValueKey('home-budget-${row.type.name}-${row.id}')),
            ],
          ),
        ),
      ),
    ),
  );

  Widget _figure(BuildContext context, WidgetRef ref, Usage total) {
    final formatter = ref.watch(moneyFormatterProvider);
    final isOver = total.left.isNegative;
    final isIncome = plan.mode == BudgetMode.parts;
    final each = plan.perDay;
    return MergeSemantics(
      child: Column(
        key: const Key('home-budget-left'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            context.t(
              isOver
                  ? (isIncome ? 'budgets.widget.over_income' : 'budgets.limits.over')
                  : (isIncome ? 'budgets.widget.left_income' : 'budgets.limits.left_now'),
            ),
            style: AppText.caption,
          ),
          MoneyText(positive(total.left), style: AppText.statFigure),
          if (!isOver && plan.daysLeft > 0 && each != null && each.amount > 0)
            Text(
              counted(context.strings, 'budgets.limits.per_day', plan.daysLeft, {
                'amount': formatter.format(wholeUnits(each, formatter.exponentOf(each.currency))),
              }),
              style: AppText.caption,
            ),
        ],
      ),
    );
  }
}

class _Row extends ConsumerWidget {
  const _Row(this.row, {super.key});

  final WidgetRow row;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final WidgetRow(:usage, :isSavings) = row;
    final marked = !isSavings && usage.standing.isMarked;
    String nameOf(LimitScope scope) => switch (scopeNameOf(ref, scope, row.id)) {
      (:final name?, isLoading: _, failed: _) => name,
      (name: _, isLoading: true, failed: _) => '…',
      _ => context.t('budgets.${scope.words}.unnamed'),
    };
    final name = switch (row.type) {
      PlanRowType.category => row.category?.name ?? context.t('budgets.no_category'),
      PlanRowType.group => context.t('budgets.groups.${row.id}'),
      PlanRowType.project => nameOf(LimitScope.project),
      PlanRowType.costCenter => nameOf(LimitScope.costCenter),
    };
    final left = !isSavings
        ? leftText(context, ref, usage)
        : usage.left.amount > 0
        ? context.t('budgets.percent.to_go', {'amount': ref.watch(moneyFormatterProvider).format(usage.left)})
        : context.t('budgets.percent.saved');
    return MergeSemantics(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        spacing: 6,
        children: [
          Wrap(
            alignment: WrapAlignment.spaceBetween,
            crossAxisAlignment: WrapCrossAlignment.center,
            spacing: AppSpacing.md,
            children: [
              Text(name, style: AppText.rowTitle),
              StatusText(left, color: marked ? AppColors.attention : AppColors.muted),
            ],
          ),
          WorkProgress(usage.usedPart, color: marked ? AppColors.attention : AppColors.primary),
        ],
      ),
    );
  }
}
