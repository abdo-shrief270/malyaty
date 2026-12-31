import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show isoDay, pickDay;
import '../domain/due.dart';
import 'contacts_providers.dart';
import 'due_form_screen.dart';
import 'due_list.dart';
import 'parts.dart';

/// The `dues` entry of the navigation: what others owe the workspace and what it owes them, one side at a time. The most
/// urgent come first; the total comes from the API.
class DuesScreen extends ConsumerWidget {
  const DuesScreen({super.key, this.direction = DueDirection.receivable});

  /// The side it opens with.
  final DueDirection direction;

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      _Dues(key: ValueKey(ref.watch(contactsOwnerProvider)), direction: direction);
}

class _Dues extends ConsumerStatefulWidget {
  const _Dues({super.key, required this.direction});

  final DueDirection direction;

  @override
  ConsumerState<_Dues> createState() => _DuesState();
}

class _DuesState extends ConsumerState<_Dues> {
  late DueDirection _direction = widget.direction;
  DueState _state = DueState.owed;
  _KindAndDay _more = const (kind: null, from: null, to: null);

  DueQuery get _query =>
      (contactId: null, direction: _direction, state: _state, kind: _more.kind, from: _more.from, to: _more.to);

  bool get _hasMore => _more != const (kind: null, from: null, to: null);

  Future<void> _pickMore() async {
    final picked = await showAppSheet<_KindAndDay>(
      context,
      title: context.t('dues.filter'),
      builder: (_) => _MoreFilters(now: _more),
    );
    if (picked != null && mounted) setState(() => _more = picked);
  }

  @override
  Widget build(BuildContext context) {
    final feed = ref.watch(dueFeedProvider(_query));
    if (!feed.hasValue && feed.error is ForbiddenFailure) {
      return AppPage(
        title: context.t('nav.dues'),
        children: [LoadError(feed.error!, onRetry: () {})],
      );
    }
    final canCreate = ref.watch(canProvider('dues.create'));
    final canUpdate = ref.watch(canProvider('dues.update'));
    final canManage = ref.watch(canProvider('dues.manage'));
    // Somebody is chosen for a new due, so it needs the contacts too.
    final seesContacts = ref.watch(canProvider('contacts.view'));
    final plain = _state == DueState.owed && !_hasMore;
    Widget note(String key) => Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
      child: Text(context.t(key), style: AppText.caption),
    );
    return AppPage(
      title: context.t('nav.dues'),
      actions: const [EyeAction()],
      onRefresh: () => ref.read(dueFeedLoaderProvider(_query).notifier).refresh(),
      bottom: canCreate && seesContacts
          ? AppButton(
              key: const Key('dues-add'),
              label: context.t('dues.add'),
              icon: LucideIcons.plus,
              onPressed: () => addDue(context, direction: _direction),
            )
          : null,
      children: [
        DirectionChoice(selected: _direction, onChanged: (direction) => setState(() => _direction = direction)),
        const SizedBox(height: AppSpacing.md),
        FilterChips(
          label: context.t('dues.state'),
          children: [
            for (final state in DueState.values)
              FilterChoice(
                key: ValueKey('dues-${state.name}'),
                label: context.t('dues.state.${state.name}'),
                selected: state == _state,
                onTap: () => setState(() => _state = state),
              ),
            FilterChoice(
              key: const Key('dues-filter'),
              label: context.t('dues.filter'),
              icon: LucideIcons.slidersHorizontal,
              selected: _hasMore,
              onTap: _pickMore,
            ),
          ],
        ),
        if (_hasMore) _chosen(context),
        if (canCreate && !seesContacts) note('dues.needs_contacts'),
        if (!canCreate && !canUpdate) note('dues.read_only') else if (canUpdate && !canManage) note('dues.own_only'),
        const SectionGap(),
        DueList(
          query: _query,
          empty: context.t(plain ? 'dues.empty_${_direction.name}' : 'dues.empty_filter'),
          above: _total,
        ),
      ],
    );
  }

  /// The kind and the days that are chosen, in words, with a way back.
  Widget _chosen(BuildContext context) {
    final strings = context.strings;
    final (:kind, :from, :to) = _more;
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            [
              if (kind != null) context.t('dues.kind.${kind.api}'),
              if (from != null) context.t('dues.filter_from_on', {'date': formatIsoDay(strings, from)}),
              if (to != null) context.t('dues.filter_to_on', {'date': formatIsoDay(strings, to)}),
            ].join(' · '),
            key: const Key('dues-chosen'),
            style: AppText.body,
          ),
          AppButton(
            key: const Key('dues-filter-clear'),
            label: context.t('dues.filter_clear'),
            kind: AppButtonKind.text,
            expand: false,
            onPressed: () => setState(() => _more = const (kind: null, from: null, to: null)),
          ),
        ],
      ),
    );
  }

  /// What is left of all of them, or what was paid. Cancelled ones count for nothing.
  Widget? _total(BuildContext context, DueTotals totals) {
    if (_state == DueState.cancelled) return null;
    final paid = _state == DueState.settled;
    final money = (paid ? totals.amount : totals.remaining)[_direction]!;
    // Nothing is on the list: the sentence says so.
    if (money.amount == 0 && totals.unconverted.isEmpty) return null;
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: MergeSemantics(
        child: Column(
          key: const Key('dues-total'),
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(context.t('dues.${paid ? 'total_paid' : 'total'}_${_direction.name}'), style: AppText.heroLabel),
            TotalFigure(money, isConverted: totals.isConverted, unconverted: totals.unconverted),
          ],
        ),
      ),
    );
  }
}

/// The filters that are needed less often. The days are `YYYY-MM-DD`.
typedef _KindAndDay = ({DueKind? kind, String? from, String? to});

class _MoreFilters extends ConsumerStatefulWidget {
  const _MoreFilters({required this.now});

  final _KindAndDay now;

  @override
  ConsumerState<_MoreFilters> createState() => _MoreFiltersState();
}

class _MoreFiltersState extends ConsumerState<_MoreFilters> {
  late DueKind? _kind = widget.now.kind;
  late String? _from = widget.now.from;
  late String? _to = widget.now.to;

  Future<void> _pickKind() async {
    final picked = await pickChoice(
      context,
      title: context.t('dues.filter_kind'),
      current: _kind?.api ?? '',
      choices: [
        Choice('', context.t('dues.filter_any')),
        for (final kind in DueKind.values) Choice(kind.api, context.t('dues.kind.${kind.api}')),
      ],
    );
    if (picked != null && mounted) setState(() => _kind = picked.isEmpty ? null : DueKind.parse(picked));
  }

  /// The last day is never before the first one.
  Future<String?> _pickDay(String? current, {String? first, String? last}) {
    final today = isoDay(ref.read(clockProvider)().toLocal());
    return pickDay(
      context,
      current: current ?? today,
      first: first ?? firstDueDay,
      last: last ?? lastDueDay,
      today: today,
    );
  }

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      AppListCard(
        children: [
          AppListRow(
            key: const Key('filter-kind'),
            title: context.t('dues.filter_kind'),
            caption: context.t(_kind == null ? 'dues.filter_any' : 'dues.kind.${_kind!.api}'),
            chevron: true,
            onTap: _pickKind,
          ),
          DayRow(
            key: const Key('filter-from'),
            title: context.t('dues.filter_from'),
            day: _from,
            none: context.t('dues.filter_day_any'),
            clearLabel: context.t('dues.filter_from_clear'),
            onPick: () async {
              final day = await _pickDay(_from, last: _to);
              if (day != null && mounted) setState(() => _from = day);
            },
            onClear: () => setState(() => _from = null),
          ),
          DayRow(
            key: const Key('filter-to'),
            title: context.t('dues.filter_to'),
            day: _to,
            none: context.t('dues.filter_day_any'),
            clearLabel: context.t('dues.filter_to_clear'),
            onPick: () async {
              final day = await _pickDay(_to, first: _from);
              if (day != null && mounted) setState(() => _to = day);
            },
            onClear: () => setState(() => _to = null),
          ),
        ],
      ),
      const SizedBox(height: AppSpacing.sm),
      Text(context.t('dues.filter_day_help'), style: AppText.caption),
      const SizedBox(height: AppSpacing.lg),
      AppButton(
        key: const Key('filter-apply'),
        label: context.t('dues.filter_apply'),
        onPressed: () => Navigator.of(context).pop((kind: _kind, from: _from, to: _to)),
      ),
    ],
  );
}
