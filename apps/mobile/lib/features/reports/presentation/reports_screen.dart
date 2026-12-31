import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryKind;
import '../domain/report.dart';
import '../domain/report_query.dart';
import 'filter_sheet.dart';
import 'parts.dart';
import 'period_sheet.dart';
import 'reports_providers.dart';
import 'views.dart';

/// Opens the reports with [view] in front. It needs `reports.view`.
Future<void> openReports(BuildContext context, [ReportView view = ReportView.category]) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: ReportsScreen(view: view)),
  ),
);

/// The `reports` entry of the navigation: one page with three views. Each starts with one sentence, then a picture, then
/// every number as text. The period and the filters stay when the view changes.
class ReportsScreen extends ConsumerWidget {
  const ReportsScreen({super.key, this.view = ReportView.category});

  /// What it opens with.
  final ReportView view;

  // Another workspace starts anew: its accounts and categories are others.
  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      _Reports(key: ValueKey(ref.watch(reportsOwnerProvider)), view: view);
}

class _Reports extends ConsumerStatefulWidget {
  const _Reports({super.key, required this.view});

  final ReportView view;

  @override
  ConsumerState<_Reports> createState() => _ReportsState();
}

class _ReportsState extends ConsumerState<_Reports> {
  late ReportView _view = widget.view;

  /// Null until one is chosen: each view opens with the period that says the most in it.
  ReportPeriod? _period;
  ReportInterval _interval = ReportInterval.month;
  ReportFilters _filters = _noFilters;

  static const ReportFilters _noFilters = (
    account: null,
    contact: null,
    tag: null,
    category: null,
    kind: CategoryKind.expense,
  );

  bool get _isCashFlow => _view == ReportView.cashFlow;

  ReportQuery get _query {
    final today = todayOnPhone(ref.watch(clockProvider));
    final chosen = _period;
    // "This month" is another month once it is over.
    final period = chosen != null && chosen.choice == PeriodChoice.own
        ? chosen
        : ReportPeriod.of(
            chosen?.choice ?? (_view == ReportView.trend ? PeriodChoice.lastTwelveMonths : PeriodChoice.thisMonth),
            today,
          );
    return ReportQuery(
      view: _view,
      period: period,
      kind: _isCashFlow ? CategoryKind.expense : _filters.kind,
      interval: _view == ReportView.category ? ReportInterval.month : _interval,
      account: _filters.account,
      // A balance belongs to a whole account: the cash flow takes no other filter.
      contact: _isCashFlow ? null : _filters.contact,
      tag: _isCashFlow ? null : _filters.tag,
      category: _isCashFlow ? null : _filters.category,
      isOpening: chosen == null && _filters == _noFilters && _interval == ReportInterval.month,
    );
  }

  Future<void> _pickPeriod(ReportPeriod now) async {
    final picked = await pickPeriod(context, now);
    if (picked != null && mounted) setState(() => _period = picked);
  }

  Future<void> _pickFilters() async {
    final picked = await pickReportFilters(context, view: _view, now: _filters);
    if (picked != null && mounted) setState(() => _filters = picked);
  }

  /// A category belongs to one kind: it does not come along to the other.
  void _show(CategoryKind kind) {
    if (kind == _filters.kind) return;
    setState(
      () => _filters = (
        account: _filters.account,
        contact: _filters.contact,
        tag: _filters.tag,
        category: null,
        kind: kind,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final strings = context.strings;
    final query = _query;
    final report = ref.watch(reportProvider(query));
    void retry() => ref.invalidate(reportLoaderProvider(query));
    // Without the right to see them there is nothing to choose either.
    final isRefused = !report.hasValue && report.error is ForbiddenFailure;

    return AppPage(
      title: strings.t('nav.reports'),
      actions: const [
        Padding(
          padding: EdgeInsetsDirectional.only(end: AppSpacing.md),
          child: BalanceToggleButton(),
        ),
      ],
      onRefresh: () => ref.read(reportLoaderProvider(query).notifier).refresh(),
      children: [
        if (!isRefused) ...[..._choices(context, query), const SectionGap()],
        Loading<Loaded<Report>>(
          value: report,
          onRetry: retry,
          rows: 5,
          builder: (context, loaded) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (loaded.stale) ...[
                NoticeCard(
                  icon: LucideIcons.wifiOff,
                  message: strings.t('home.offline'),
                  actionLabel: strings.t('common.try_again'),
                  onAction: retry,
                ),
                const SectionGap(),
              ],
              switch (loaded.value) {
                final CategoryReport report => CategoryView(report: report, query: query),
                final TrendReport report => TrendView(report: report, query: query),
                final CashFlowReport report => CashFlowView(report: report, query: query),
              },
            ],
          ),
        ),
      ],
    );
  }

  List<Widget> _choices(BuildContext context, ReportQuery query) {
    final strings = context.strings;
    final words = [
      for (final named in [query.account, query.category, query.tag, query.contact]) ?named?.name,
    ];
    final canFilter = filterRights(_view).any((right) => ref.watch(canProvider(right)));
    final leavesOut = _isCashFlow && (_filters.contact != null || _filters.tag != null || _filters.category != null);
    String viewName(ReportView view) => switch (view) {
      ReportView.category => strings.t('reports.view.category'),
      ReportView.trend => strings.t('reports.view.trend_${_interval.name}'),
      ReportView.cashFlow => strings.t('reports.view.cash_flow'),
    };
    return [
      ChoiceGroup(
        label: strings.t('reports.view'),
        children: [
          for (final view in ReportView.values)
            ChoiceChipButton(
              key: ValueKey('report-view-${view.name}'),
              label: viewName(view),
              selected: view == _view,
              onTap: () => setState(() => _view = view),
            ),
        ],
      ),
      const Padding(
        padding: EdgeInsetsDirectional.symmetric(vertical: AppSpacing.md),
        child: Divider(),
      ),
      if (_view == ReportView.category)
        ChoiceGroup(
          label: strings.t('reports.kind'),
          children: [
            for (final kind in CategoryKind.values)
              ChoiceChipButton(
                key: ValueKey('report-kind-${kind.name}'),
                label: strings.t('reports.kind.${kind.name}'),
                selected: kind == _filters.kind,
                onTap: () => _show(kind),
              ),
          ],
        )
      else
        ChoiceGroup(
          label: strings.t('reports.interval'),
          children: [
            for (final interval in ReportInterval.values)
              ChoiceChipButton(
                key: ValueKey('report-interval-${interval.name}'),
                label: strings.t('reports.interval.${interval.name}'),
                selected: interval == _interval,
                onTap: () => setState(() => _interval = interval),
              ),
          ],
        ),
      const SizedBox(height: AppSpacing.sm),
      Wrap(
        spacing: AppSpacing.sm,
        runSpacing: AppSpacing.sm,
        children: [
          ChoiceChipButton(
            key: const Key('report-period'),
            icon: LucideIcons.calendar,
            label: periodName(strings, query.period),
            onTap: () => _pickPeriod(query.period),
          ),
          if (canFilter)
            ChoiceChipButton(
              key: const Key('report-filter'),
              icon: LucideIcons.slidersHorizontal,
              label: strings.t('reports.filter'),
              isHighlighted: words.isNotEmpty,
              onTap: _pickFilters,
            ),
        ],
      ),
      if (words.isNotEmpty) ...[
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
          child: Text(words.join(' · '), key: const Key('report-filter-words'), style: AppText.body),
        ),
        AppButton(
          key: const Key('report-filter-clear'),
          label: strings.t('reports.filter.clear'),
          kind: AppButtonKind.text,
          expand: false,
          onPressed: () =>
              setState(() => _filters = (account: null, contact: null, tag: null, category: null, kind: _filters.kind)),
        ),
      ],
      if (leavesOut)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
          child: Text(
            strings.t('reports.filter.only_account'),
            key: const Key('report-only-account'),
            style: AppText.caption,
          ),
        ),
    ];
  }
}
