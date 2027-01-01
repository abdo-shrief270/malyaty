import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show BudgetGroup, CategoryIcon;
// The page "More" opens for categories.
import '../../categories/presentation/categories_screen.dart' show CategoriesScreen;
import '../../goals/goals_feature.dart' show openGoals;
import '../../projects/projects_feature.dart' show WorkProgress, counted, isolate, wholeUnits;
import '../../transactions/transactions_feature.dart' show OwnerGuard, RoundIcon;
import '../domain/budget.dart';
import '../domain/plan_month.dart';
import 'envelope_form_screen.dart';
import 'parts.dart';
import 'setup_screen.dart';

// A month in each of the three ways.

/// A month with a limit for each category: what may still be spent of all of them, and how far each one is.
class LimitsPlan extends ConsumerWidget {
  const LimitsPlan(this.plan, {super.key, required this.monthIs});

  final MonthPlan plan;
  final MonthIs monthIs;

  String _label(BuildContext context) => (plan.total?.left.isNegative ?? false)
      ? context.t('budgets.limits.over')
      : context.t('budgets.limits.left_${monthIs.name}', {'month': planMonth(context.strings, plan.month)});

  String _about(BuildContext context, MoneyFormatter formatter) {
    final MonthPlan(:total, :daysLeft, :perDay) = plan;
    if (total == null || monthIs == MonthIs.ahead) return '';
    if ((daysLeft ?? 0) > 0 && (perDay?.amount ?? 0) > 0) {
      final each = wholeUnits(perDay!, formatter.exponentOf(perDay.currency));
      return counted(context.strings, 'budgets.limits.per_day', daysLeft!, {'amount': formatter.format(each)});
    }
    return context.t('budgets.limits.of_all', {
      'spent': formatter.format(total.spent),
      'amount': formatter.format(total.toSpend),
    });
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final limits = plan.limits;
    if (limits.isEmpty) {
      final isPast = monthIs == MonthIs.past;
      final canPlan = !isPast && ref.watch(canProvider('budgets.manage'));
      return EmptyState(
        message: context.t(isPast ? 'budgets.limits.none_then' : 'budgets.limits.empty'),
        actionLabel: canPlan ? context.t('budgets.limits.start') : null,
        onAction: canPlan ? () => openBudgetSetup(context) : null,
      );
    }
    final formatter = ref.watch(moneyFormatterProvider);
    final names = {for (final item in limits) item.budget.scopeId: item.budget.category!.name};
    final days = daysOf(plan.month);
    final total = plan.total;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (total != null) ...[
          PlanFigure(
            key: const Key('budget-figure'),
            label: _label(context),
            money: positive(total.left),
            about: _about(context, formatter),
          ),
          const SectionGap(),
        ],
        PlanCard(
          title: context.t('budgets.limits.title'),
          note: total == null
              ? null
              : context.t('budgets.of_total', {
                  'spent': formatter.format(total.spent),
                  'amount': formatter.format(total.toSpend),
                }),
          children: [
            for (final (at, (:budget, :usage)) in limits.indexed) ...[
              if (at > 0) const PlanInset(child: Divider()),
              UsageRow(
                key: ValueKey('limit-${budget.scopeId}'),
                icon: CategoryIcon(icon: budget.category!.icon, color: budget.category!.color),
                name: budget.category!.name,
                usage: usage,
                // It counts in the limit it is inside of as well.
                note: switch (names[budget.category!.parentId]) {
                  null => null,
                  final parent => context.t('budgets.limits.inside', {'name': isolate(parent)}),
                },
                onTap: monthIs == MonthIs.ahead ? null : spentLink(context, ref, days, category: budget.category),
              ),
            ],
          ],
        ),
      ],
    );
  }
}

/// A month in envelopes: what is still to share out, and what is left in each.
class EnvelopesPlan extends ConsumerWidget {
  const EnvelopesPlan(this.plan, {super.key, required this.monthIs});

  final EnvelopeMonth plan;
  final MonthIs monthIs;

  String _about(BuildContext context, MoneyFormatter formatter) {
    final before = plan.fromBefore;
    final main = context.t(
      switch (monthIs) {
        MonthIs.past => 'budgets.envelopes.about_past',
        MonthIs.now => 'budgets.envelopes.about',
        MonthIs.ahead => 'budgets.envelopes.about_ahead',
      },
      {
        'income': formatter.format(plan.income),
        'allotted': formatter.format(plan.allotted),
        'month': planMonth(context.strings, plan.month),
      },
    );
    if (before.amount == 0) return main;
    final came = context.t(before.isNegative ? 'budgets.envelopes.from_before_less' : 'budgets.envelopes.from_before', {
      'amount': formatter.format(positive(before)),
    });
    return '$main. $came';
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final formatter = ref.watch(moneyFormatterProvider);
    // An earlier month can belong to an earlier time with envelopes, which the API leaves as it was.
    final mayFill = monthIs != MonthIs.past && ref.watch(canProvider('budgets.update'));
    final mayStart = mayFill && monthIs == MonthIs.now;
    final days = monthIs == MonthIs.ahead ? null : daysOf(plan.month);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        PlanFigure(
          key: const Key('budget-figure'),
          label: context.t(plan.toAllot.isNegative ? 'budgets.envelopes.too_much' : 'budgets.envelopes.to_share'),
          money: positive(plan.toAllot),
          about: _about(context, formatter),
        ),
        const SectionGap(),
        if (plan.envelopes.isEmpty)
          EmptyState(
            message: context.t('budgets.envelopes.empty'),
            actionLabel: mayStart ? context.t('budgets.envelopes.start') : null,
            onAction: mayStart ? () => openBudgetSetup(context) : null,
          ),
        for (final (at, envelope) in plan.envelopes.indexed) ...[
          if (at > 0) const SectionGap(factor: 0.7),
          _EnvelopeCard(
            key: ValueKey('envelope-${envelope.category.id}'),
            envelope: envelope,
            onOpen: days == null ? null : spentLink(context, ref, days, category: envelope.category),
            onAdd: mayFill ? () => addToEnvelope(context, month: plan.month, category: envelope.category) : null,
          ),
        ],
        if (plan.withoutSpent.amount > 0) ...[
          const SectionGap(),
          PlanCard(
            key: const Key('without-envelope'),
            title: context.t('budgets.envelopes.without'),
            children: [
              PlanInset(
                child: Text(
                  context.t('budgets.envelopes.without_text', {'amount': formatter.format(plan.withoutSpent)}),
                  style: AppText.caption,
                ),
              ),
              const SizedBox(height: AppSpacing.sm),
              SpentRows(plan.without, days: days),
            ],
          ),
        ],
      ],
    );
  }
}

class _EnvelopeCard extends ConsumerWidget {
  const _EnvelopeCard({super.key, required this.envelope, required this.onOpen, required this.onAdd});

  final Envelope envelope;
  final VoidCallback? onOpen;
  final VoidCallback? onAdd;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final (:category, :usage, :rollover) = envelope;
    final isOver = usage.left.isNegative;
    final there = usage.toSpend;
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.card),
      clipBehavior: Clip.antiAlias,
      child: OnSurface(
        child: Stack(
          children: [
            MergeSemantics(
              child: InkWell(
                onTap: onOpen,
                child: Padding(
                  padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    spacing: 6,
                    children: [
                      Padding(
                        padding: EdgeInsetsDirectional.only(end: onAdd == null ? 0 : 52),
                        child: Row(
                          spacing: AppSpacing.md,
                          children: [
                            CategoryIcon(icon: category.icon, color: category.color),
                            Expanded(child: Text(category.name, style: AppText.rowTitle)),
                          ],
                        ),
                      ),
                      MoneyText(
                        usage.left,
                        style: isOver ? AppText.statFigure.copyWith(color: AppColors.attention) : AppText.statFigure,
                      ),
                      if (isOver)
                        StatusText(context.t(rollover ? 'budgets.envelopes.over_stays' : 'budgets.envelopes.over'))
                      else
                        Text(
                          context.t('budgets.envelopes.left_of', {
                            'amount': ref.watch(moneyFormatterProvider).format(there),
                          }),
                          style: AppText.caption,
                        ),
                      // It empties: what is full is what is left.
                      WorkProgress(isOver || there.amount == 0 ? 0 : 100 - usage.usedPart, color: AppColors.primary),
                    ],
                  ),
                ),
              ),
            ),
            if (onAdd != null)
              PositionedDirectional(
                top: AppSpacing.cardPadding - 4,
                end: AppSpacing.cardPadding - 4,
                child: AppIconButton(
                  key: ValueKey('envelope-add-${category.id}'),
                  icon: LucideIcons.plus,
                  label: context.t('budgets.envelopes.add_to', {'name': isolate(category.name)}),
                  onPressed: onAdd,
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// A month split into needs, wants and savings.
class PartsPlan extends ConsumerWidget {
  const PartsPlan(this.plan, this.parts, {super.key, required this.monthIs});

  final MonthPlan plan;
  final PartsMonth parts;
  final MonthIs monthIs;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final formatter = ref.watch(moneyFormatterProvider);
    final month = {'month': planMonth(context.strings, plan.month)};
    final days = monthIs == MonthIs.ahead ? null : daysOf(plan.month);
    final mayMark = ref.watch(canProvider('categories.update'));
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        PlanFigure(
          key: const Key('budget-figure'),
          label: context.t('budgets.percent.received'),
          money: plan.income,
          about: switch (monthIs) {
            MonthIs.ahead => context.t('budgets.percent.ahead', month),
            MonthIs.past => context.t(
              parts.hasIncome ? 'budgets.percent.about_past' : 'budgets.percent.no_income_then',
              month,
            ),
            MonthIs.now => context.t(parts.hasIncome ? 'budgets.percent.about' : 'budgets.percent.no_income'),
          },
        ),
        const SectionGap(),
        for (final (at, group) in parts.groups.indexed) ...[
          if (at > 0) const SectionGap(factor: 0.7),
          _GroupCard(key: ValueKey('group-${group.group.name}'), month: group, hasIncome: parts.hasIncome, days: days),
        ],
        if (parts.withoutSpent.amount > 0) ...[
          const SectionGap(),
          PlanCard(
            key: const Key('without-group'),
            title: context.t('budgets.percent.without'),
            children: [
              PlanInset(
                child: Text(
                  context.t('budgets.percent.without_text', {'amount': formatter.format(parts.withoutSpent)}),
                  style: AppText.caption,
                ),
              ),
              const SizedBox(height: AppSpacing.sm),
              SpentRows(parts.withoutGroup, days: days),
              if (mayMark)
                PlanInset(
                  child: Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: AppButton(
                      key: const Key('mark-categories'),
                      label: context.t('budgets.percent.choose_groups'),
                      kind: AppButtonKind.text,
                      expand: false,
                      onPressed: () => Navigator.of(context)
                          .push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: CategoriesScreen()))),
                    ),
                  ),
                ),
            ],
          ),
        ],
        if (parts.unconverted.isNotEmpty) ...[
          const SectionGap(),
          StatusText(
            context.t('budgets.percent.unconverted', {
              'currencies': parts.unconverted.map(formatter.currencyLabel).join(context.t('common.list_separator')),
            }),
          ),
        ],
      ],
    );
  }
}

class _GroupCard extends ConsumerWidget {
  const _GroupCard({super.key, required this.month, required this.hasIncome, required this.days});

  final GroupMonth month;
  final bool hasIncome;
  final ({String from, String to})? days;

  /// How many of its categories are named.
  static const _named = 5;

  static const _icons = {
    BudgetGroup.needs: LucideIcons.house,
    BudgetGroup.wants: LucideIcons.coffee,
    BudgetGroup.savings: LucideIcons.piggyBank,
  };

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final format = ref.watch(moneyFormatterProvider).format;
    final GroupMonth(:group, :usage, :categories) = month;
    final isSavings = group == BudgetGroup.savings;
    final isSaved = isSavings && hasIncome && usage.left.amount <= 0;
    final isMarked = !isSavings && usage.standing.isMarked;
    final more = categories.length - _named;
    return PlanCard(
      children: [
        MergeSemantics(
          child: PlanInset(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: 6,
              children: [
                const SizedBox(height: 2),
                Row(
                  spacing: AppSpacing.md,
                  children: [
                    RoundIcon(_icons[group]!),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(context.t('budgets.groups.${group.name}'), style: AppText.sectionTitle),
                          Text(
                            context.t('budgets.percent.of_income', {'percent': month.target}),
                            style: AppText.caption,
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                MoneyText(usage.spent, style: AppText.statFigure),
                Text(context.t('budgets.of', {'amount': format(usage.amount)}), style: AppText.caption),
                WorkProgress(
                  usage.usedPart,
                  color: isSaved
                      ? AppColors.positive
                      : isMarked
                      ? AppColors.attention
                      : AppColors.primary,
                ),
                // Without income there is nothing it could be a part of.
                if (hasIncome)
                  if (isSavings)
                    StatusText(
                      isSaved
                          ? context.t('budgets.percent.saved')
                          : context.t('budgets.percent.to_go', {'amount': format(usage.left)}),
                      color: isSaved ? AppColors.positive : AppColors.ink,
                    )
                  else
                    StatusText(leftText(context, ref, usage), color: isMarked ? AppColors.attention : AppColors.ink),
              ],
            ),
          ),
        ),
        if (categories.isNotEmpty) ...[
          const SizedBox(height: AppSpacing.sm),
          SpentRows(categories.take(_named).toList(), days: days),
          if (more > 0)
            PlanInset(child: Text(context.t('budgets.percent.more', {'count': more}), style: AppText.caption)),
        ],
        if (isSavings && ref.watch(canProvider('goals.view')))
          PlanInset(
            child: Align(
              alignment: AlignmentDirectional.centerStart,
              child: AppButton(
                key: const Key('your-goals'),
                label: context.t('budgets.percent.your_goals'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: () => openGoals(context),
              ),
            ),
          ),
      ],
    );
  }
}
