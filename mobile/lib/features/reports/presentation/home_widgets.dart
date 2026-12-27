import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon;
import '../../transactions/transactions_feature.dart' show TransactionType, addTransaction;
import '../domain/report.dart';
import '../domain/report_query.dart';
import 'category_rows.dart';
import 'parts.dart';
import 'reports_providers.dart';
import 'reports_screen.dart';
import 'views.dart';

/// The question the widgets answer: this month, without filters. For the ways to the transactions.
ReportQuery _thisMonth(WidgetRef ref) => ReportQuery(
  view: ReportView.category,
  period: ReportPeriod.of(PeriodChoice.thisMonth, todayOnPhone(ref.watch(clockProvider))),
);

/// A widget of this feature: its title with the way to a report, and its states. The data of all of them comes with one
/// request. One without data shows its error, the others go on.
class _HomeWidget extends ConsumerWidget {
  const _HomeWidget({required this.id, required this.view, required this.rows, required this.builder});

  /// Its key. The string `home.widget.<key>` is its title, and its name where the home screen is arranged.
  final String id;
  final ReportView view;
  final int rows;
  final Widget Function(BuildContext context, Json data) builder;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    void retry() => ref.invalidate(homeWidgetsLoaderProvider);
    return Column(
      key: Key('widget-$id'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('home.widget.$id'),
          actionLabel: context.t('reports.widget.more'),
          onAction: () => openReports(context, view),
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<Loaded<Json?>>(
          value: ref.watch(homeWidgetProvider(id)),
          onRetry: retry,
          rows: rows,
          builder: (context, loaded) => switch (loaded.value) {
            null => ErrorState(message: context.t('reports.widget.failed'), onRetry: retry),
            final data => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                // The page says it already when nothing of it could be loaded.
                if (loaded.stale && !(ref.watch(capabilitiesProvider).value?.fromCache ?? false))
                  Padding(
                    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
                    child: Text(context.t('home.offline'), style: AppText.caption),
                  ),
                builder(context, data),
              ],
            ),
          },
        ),
      ],
    );
  }
}

/// Nothing yet this month, with the way to the first entry for whoever may add one.
class _EmptyMonth extends ConsumerWidget {
  const _EmptyMonth(this.message, {this.withAction = true});

  final String message;
  final bool withAction;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final canAdd = withAction && ref.watch(canProvider('transactions.create'));
    return EmptyState(
      message: context.t(message),
      actionLabel: canAdd ? context.t('transactions.add') : null,
      onAction: canAdd ? () => addTransaction(context) : null,
    );
  }
}

/// The home widget `month_summary`: what came in and went out this month, and how that compares with the month before.
class MonthSummaryCard extends StatelessWidget {
  const MonthSummaryCard({super.key});

  @override
  Widget build(BuildContext context) => _HomeWidget(
    id: monthSummaryKey,
    view: ReportView.trend,
    rows: 2,
    builder: (context, data) => _MonthSummary(MonthSummary.fromJson(data)),
  );
}

class _MonthSummary extends ConsumerWidget {
  const _MonthSummary(this.summary);

  final MonthSummary summary;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final MonthSummary(:figures, :days) = summary;
    if (figures.isEmpty) return const _EmptyMonth('reports.widget.empty_month');
    final query = _thisMonth(ref);
    final comparison = comparisonInWords(
      context,
      ref,
      words: 'reports.widget.spent',
      now: figures.expense,
      before: summary.previousFigures.expense,
      days: summary.previousDays,
    );
    return AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(bucketName(context.strings, ReportInterval.week, days), style: AppText.caption),
          InAndOutLines(
            income: figures.income,
            expense: figures.expense,
            net: figures.net,
            onIncome: entriesAction(context, ref, figures.income, query.entries(TransactionType.income, days)),
            onExpense: entriesAction(context, ref, figures.expense, query.entries(TransactionType.expense, days)),
          ),
          if (comparison != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
              child: Text(comparison, key: const Key('month-comparison'), style: AppText.caption),
            ),
        ],
      ),
    );
  }
}

/// The home widget `top_categories`: the biggest expenses of this month.
class TopCategoriesCard extends StatelessWidget {
  const TopCategoriesCard({super.key});

  @override
  Widget build(BuildContext context) => _HomeWidget(
    id: topCategoriesKey,
    view: ReportView.category,
    rows: 3,
    builder: (context, data) => _TopCategories(TopCategories.fromJson(data)),
  );
}

class _TopCategories extends ConsumerWidget {
  const _TopCategories(this.top);

  final TopCategories top;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (top.entries.isEmpty) {
      // The summary of the month has the button already.
      final hasSummary =
          ref.watch(capabilitiesProvider).value?.widgets.any((entry) => entry.key == monthSummaryKey) ?? false;
      return _EmptyMonth('reports.widget.empty_spent', withAction: !hasSummary);
    }
    final query = _thisMonth(ref);
    final rest = top.rest;
    return AppListCard(
      children: [
        for (final CategoryEntry(:category, :amount, :share) in top.entries)
          ShareRow(
            key: ValueKey('top-${category?.id ?? 'none'}'),
            leading: CategoryIcon(icon: category?.icon, color: category?.color),
            title: category?.name ?? context.t('categories.pick_none'),
            amount: amount,
            share: share,
            onTap: entriesAction(
              context,
              ref,
              amount,
              query.entries(
                TransactionType.expense,
                top.days,
                inside: category == null ? null : (id: category.id, name: category.name),
                withoutCategory: category == null,
              ),
            ),
          ),
        if (rest != null)
          ShareRow(
            key: const Key('top-rest'),
            leading: const _RestIcon(),
            title: context.t('reports.widget.rest', {'count': rest.count}),
            amount: rest.amount,
            share: rest.share,
            onTap: () => openReports(context),
          ),
      ],
    );
  }
}

/// On the same round ground as the icons of the categories.
class _RestIcon extends StatelessWidget {
  const _RestIcon();

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: Container(
      width: 40,
      height: 40,
      alignment: Alignment.center,
      decoration: const BoxDecoration(color: AppColors.ground, shape: BoxShape.circle),
      child: const Icon(LucideIcons.ellipsis, size: 20, color: AppColors.muted),
    ),
  );
}
