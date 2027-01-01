import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show Loaded, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show EyeAction, LoadError, Loading, OfflineNotice, OwnerGuard;
import '../domain/budget.dart';
import '../domain/plan_month.dart';
import 'budgets_providers.dart';
import 'parts.dart';
import 'plan_ways.dart';
import 'scope_limits.dart';
import 'setup_screen.dart';

/// Opens the plan of the month that runs as a page. It needs `budgets.view`.
Future<void> openBudgets(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: BudgetsScreen())));

/// The `budgets` entry of the navigation: the plan of a month, in the way that held then.
class BudgetsScreen extends ConsumerWidget {
  const BudgetsScreen({super.key});

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) => _Budgets(key: ValueKey(ref.watch(workOwnerProvider)));
}

class _Budgets extends ConsumerStatefulWidget {
  const _Budgets({super.key});

  @override
  ConsumerState<_Budgets> createState() => _BudgetsState();
}

class _BudgetsState extends ConsumerState<_Budgets> {
  /// Null for the month that runs.
  String? _chosen;

  /// The month that runs in the workspace, as its plan says. Null until that is there.
  String? _now;

  void _show(String month) => setState(() => _chosen = month == _now ? null : month);

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(monthPlanProvider(_chosen));
    if (loaded.value case final running? when _chosen == null) _now = running.value.month;
    final now = _now;
    void retry() => ref.invalidate(monthLoaderProvider(_chosen));
    if (!loaded.hasValue && loaded.error is ForbiddenFailure) {
      return AppPage(
        title: context.t('nav.budgets'),
        children: [LoadError(loaded.error!, onRetry: retry)],
      );
    }
    return AppPage(
      title: context.t('nav.budgets'),
      actions: const [EyeAction()],
      onRefresh: () => ref.read(monthLoaderProvider(_chosen).notifier).refresh(),
      children: [
        if (now != null) ...[
          _MonthRow(month: _chosen ?? now, now: now, onShow: _show, mode: loaded.value?.value.mode),
          const SectionGap(),
        ],
        Loading<Loaded<MonthPlan>>(
          value: loaded,
          onRetry: retry,
          builder: (context, loaded) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (loaded.stale) OfflineNotice(onRetry: retry),
              ..._content(context, loaded.value, _now!),
            ],
          ),
        ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, MonthPlan plan, String now) {
    final monthIs = MonthIs.of(plan.month, now: now);
    final capabilities = ref.watch(capabilitiesProvider).value;
    final hadOtherWay =
        monthIs == MonthIs.past && plan.mode != BudgetMode.none && plan.mode.api != capabilities?.budgetMode;
    final hasPlan = plan.mode != BudgetMode.none;
    return [
      if (hadOtherWay) ...[
        Text(
          context.t('budgets.other_way', {
            'month': planMonth(context.strings, plan.month),
            'way': context.t('budgets.ways.${plan.mode.api}.title'),
          }),
          key: const Key('other-way'),
          style: AppText.body.copyWith(color: AppColors.muted),
        ),
        const SectionGap(),
      ],
      switch (plan) {
        MonthPlan(mode: BudgetMode.limits) => LimitsPlan(plan, monthIs: monthIs),
        MonthPlan(mode: BudgetMode.envelopes, :final envelopes?) => EnvelopesPlan(envelopes, monthIs: monthIs),
        MonthPlan(mode: BudgetMode.parts, :final parts?) => PartsPlan(plan, parts, monthIs: monthIs),
        _ => _NoPlan(month: plan.month, monthIs: monthIs, onNow: () => _show(now)),
      },
      for (final scope in LimitScope.values)
        if (seesScope(ref, scope)) ScopeLimits(plan, scope: scope, now: now, onShow: _show),
      // Everybody has the same plan, but not the same accounts.
      if ((capabilities?.limits['members']?.used ?? 1) > 1 && (hasPlan || plan.budgets.isNotEmpty)) ...[
        const SectionGap(),
        Text(context.t('budgets.own_numbers'), key: const Key('own-numbers'), style: AppText.caption),
      ],
    ];
  }
}

/// The month on the screen with the ones around it, and the way to change the plan of the one that runs.
class _MonthRow extends ConsumerWidget {
  const _MonthRow({required this.month, required this.now, required this.onShow, required this.mode});

  final String month;
  final String now;
  final ValueChanged<String> onShow;

  /// Null while it loads.
  final BudgetMode? mode;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final after = addMonths(month, 1);
    final mode = this.mode;
    final mayChange =
        month == now &&
        mode != null &&
        mode != BudgetMode.none &&
        (ref.watch(canProvider('budgets.manage')) ||
            (mode == BudgetMode.envelopes && ref.watch(canProvider('budgets.update'))));
    return Wrap(
      spacing: AppSpacing.md,
      runSpacing: AppSpacing.sm,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        Row(
          mainAxisSize: MainAxisSize.min,
          spacing: AppSpacing.xs,
          children: [
            AppIconButton(
              key: const Key('month-before'),
              icon: LucideIcons.chevronLeftDir,
              label: context.t('budgets.month.before'),
              onPressed: () => onShow(addMonths(month, -1)),
            ),
            Flexible(
              child: Semantics(
                liveRegion: true,
                child: Text(planMonth(context.strings, month), key: const Key('month'), style: AppText.rowTitle),
              ),
            ),
            if (after.compareTo(addMonths(now, monthsAhead)) <= 0)
              AppIconButton(
                key: const Key('month-after'),
                icon: LucideIcons.chevronRightDir,
                label: context.t('budgets.month.after'),
                onPressed: () => onShow(after),
              ),
          ],
        ),
        if (month != now)
          AppButton(
            key: const Key('month-now'),
            label: context.t('budgets.month.now'),
            kind: AppButtonKind.text,
            expand: false,
            onPressed: () => onShow(now),
          ),
        if (mayChange)
          AppButton(
            key: const Key('change-plan'),
            label: context.t(mode == BudgetMode.limits ? 'budgets.change_limits' : 'budgets.change_plan'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.pencil,
            expand: false,
            onPressed: () => unawaited(openBudgetSetup(context)),
          ),
      ],
    );
  }
}

/// A month without a plan.
class _NoPlan extends ConsumerWidget {
  const _NoPlan({required this.month, required this.monthIs, required this.onNow});

  final String month;
  final MonthIs monthIs;
  final VoidCallback onNow;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (monthIs == MonthIs.past) {
      return EmptyState(
        message: context.t('budgets.none_then', {'month': planMonth(context.strings, month)}),
        actionLabel: context.t('budgets.month.now'),
        actionIcon: LucideIcons.calendar,
        onAction: onNow,
      );
    }
    final canPlan = ref.watch(canProvider('budgets.manage'));
    return EmptyState(
      message: context.t(canPlan ? 'budgets.empty' : 'budgets.empty_member'),
      actionLabel: canPlan ? context.t('budgets.start') : null,
      actionIcon: LucideIcons.gauge,
      onAction: canPlan ? () => unawaited(openBudgetSetup(context)) : null,
    );
  }
}
