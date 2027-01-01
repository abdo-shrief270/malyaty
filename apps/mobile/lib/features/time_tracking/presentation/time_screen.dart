import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart';
import '../../transactions/transactions_feature.dart'
    show EyeAction, LoadError, Loading, OfflineNotice, OwnerGuard, todayOnPhone;
import '../domain/time_entry.dart';
import '../domain/worked.dart';
import 'invoice_time_button.dart';
import 'parts.dart';
import 'time_form_screen.dart';
import 'time_providers.dart';

/// Opens the time as a page: a week at a time, or all of it on [project]. It needs `time_tracking.view`.
Future<void> openTime(BuildContext context, {Project? project}) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: TimeScreen(project: project)),
  ),
);

/// The `time` entry of the navigation: the time everybody worked, a week at a time, day by day. With a [project] it is
/// all the time on that one.
class TimeScreen extends ConsumerWidget {
  const TimeScreen({super.key, this.project});

  final Project? project;

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      _Time(key: ValueKey(ref.watch(workOwnerProvider)), project: project);
}

class _Time extends ConsumerStatefulWidget {
  const _Time({super.key, required this.project});

  final Project? project;

  @override
  ConsumerState<_Time> createState() => _TimeState();
}

class _TimeState extends ConsumerState<_Time> {
  /// The Saturday of an earlier week. Null for this one, also when a new week begins meanwhile.
  String? _earlier;

  String? get _projectId => widget.project?.id;

  Future<void> _refresh(TimeQuery query) => Future.wait([
    ref.read(timeFeedLoaderProvider(query).notifier).refresh(),
    ref.read(timeSumsLoaderProvider(_projectId).notifier).refresh(),
  ]);

  @override
  Widget build(BuildContext context) {
    final projectId = _projectId;
    final thisWeek = weekStart(todayOnPhone(ref));
    final week = _earlier ?? thisWeek;
    final TimeQuery query = projectId != null
        ? timeOf(projectId)
        : (projectId: null, from: week, to: addDays(week, 6), toInvoice: false);
    final feed = ref.watch(timeFeedProvider(query));
    void retry() => ref.invalidate(timeFeedLoaderProvider(query));
    final project = projectId == null || !ref.watch(canProvider('projects.view'))
        ? widget.project
        : ref.watch(projectProvider(projectId)).value?.value ?? widget.project;
    final title = project == null
        ? context.t('nav.time')
        : context.t('time.title_of', {'project': isolate(project.name)});
    if (!feed.hasValue && feed.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [LoadError(feed.error!, onRetry: retry)],
      );
    }
    return AppPage(
      title: title,
      actions: [if (ref.watch(canProvider('invoicing.view'))) const EyeAction()],
      onRefresh: () => _refresh(query),
      bottom: ref.watch(canAddTimeProvider)
          ? AppButton(
              key: const Key('time-add'),
              label: context.t('time.quick'),
              icon: LucideIcons.plus,
              onPressed: () => addTime(context, project: project),
            )
          : null,
      children: [
        _sums(context),
        const SectionGap(factor: 1.5),
        if (projectId == null) _weekTitle(context, week, thisWeek) else SectionTitle(title: context.t('time.all')),
        const SizedBox(height: AppSpacing.sm),
        Loading<WorkFeed<TimeEntry>>(
          value: feed,
          onRetry: retry,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: retry),
              if (feed.items.isEmpty)
                EmptyState(message: context.t(projectId == null ? 'time.empty_week' : 'time.empty_project')),
              for (final (at, day) in timeDays(feed.items, hasMore: feed.nextCursor != null).indexed) ...[
                if (at > 0) const SectionGap(factor: 0.7),
                _day(context, day),
              ],
              MoreButton(feed: feed, onMore: ref.read(timeFeedLoaderProvider(query).notifier).loadMore),
            ],
          ),
        ),
      ],
    );
  }

  Widget _weekTitle(BuildContext context, String week, String thisWeek) {
    String day(String date) => formatIsoDay(context.strings, date);
    final isThisWeek = week == thisWeek;
    return Row(
      children: [
        Expanded(
          child: Semantics(
            header: true,
            liveRegion: true,
            child: Text(
              isThisWeek
                  ? context.t('time.this_week')
                  : context.t('time.week_of', {'from': day(week), 'to': day(addDays(week, 6))}),
              key: const Key('time-week'),
              style: AppText.sectionTitle,
            ),
          ),
        ),
        AppIconButton(
          key: const Key('week-before'),
          icon: LucideIcons.chevronLeftDir,
          label: context.t('time.week_before'),
          onPressed: () => setState(() => _earlier = addDays(week, -7)),
        ),
        if (!isThisWeek)
          AppIconButton(
            key: const Key('week-after'),
            icon: LucideIcons.chevronRightDir,
            label: context.t('time.week_after'),
            onPressed: () => setState(() {
              final next = addDays(week, 7);
              _earlier = next.compareTo(thisWeek) >= 0 ? null : next;
            }),
          ),
      ],
    );
  }

  Widget _day(BuildContext context, TimeDay group) {
    final minutes = group.minutes;
    return Column(
      key: ValueKey('day-${group.day}'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, end: AppSpacing.xs, bottom: 6),
          child: Row(
            children: [
              Expanded(
                child: Text(
                  workDayName(context, group.day, todayOnPhone(ref)),
                  style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
                ),
              ),
              if (minutes != null) Text(duration(context.strings, minutes), style: AppText.caption),
            ],
          ),
        ),
        AppListCard(
          children: [for (final entry in group.entries) TimeRow(key: ValueKey('time-${entry.id}'), entry: entry)],
        ),
      ],
    );
  }

  /// This week, this month, and what can go on an invoice with the button that puts it there.
  Widget _sums(BuildContext context) {
    final projectId = _projectId;
    final seesInvoices = ref.watch(canProvider('invoicing.view'));
    final bill = ref.watch(mayBillWorkProvider);
    return Loading<Loaded<TimeSums>>(
      value: ref.watch(timeSumsProvider(projectId)),
      rows: 1,
      onRetry: () => ref.invalidate(timeSumsLoaderProvider(projectId)),
      builder: (context, loaded) {
        final (:week, :month, :open) = loaded.value;
        final worth = open.worth;
        return Column(
          key: const Key('time-sums'),
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            TileGrid(
              children: [
                _tile(context, 'time.this_week', week.minutes),
                _tile(context, 'time.this_month', month.minutes),
              ],
            ),
            if (seesInvoices) ...[
              const SizedBox(height: AppSpacing.md),
              _tile(
                context,
                'time.not_invoiced',
                open.notInvoiced,
                under: worth == null || worth.amount == 0
                    ? null
                    : context.t('time.worth', {'amount': ref.watch(moneyFormatterProvider).format(worth)}),
              ),
              ConversionNote(isConverted: open.isConverted, unconverted: open.unconverted),
            ],
            if (bill != null && open.notInvoiced > 0) ...[
              const SizedBox(height: AppSpacing.md),
              InvoiceTimeButton(minutes: open.notInvoiced, projectId: projectId, bill: bill),
            ],
          ],
        );
      },
    );
  }

  Widget _tile(BuildContext context, String label, int minutes, {String? under}) => MergeSemantics(
    child: StatTile(
      label: context.t(label),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(duration(context.strings, minutes), style: AppText.statFigure),
          if (under != null) Text(under, style: AppText.caption),
        ],
      ),
    ),
  );
}
