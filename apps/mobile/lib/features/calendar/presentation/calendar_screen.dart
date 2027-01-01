import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/rendering.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../forecast/forecast_feature.dart' show AheadWords, MovementRow, addMonths, monthOf;
import '../../projects/projects_feature.dart' show Loaded, workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show addScheduled, canAddScheduledProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, LoadError, OfflineNotice, OwnerGuard, TransactionQuery, openTransactions;
import '../domain/calendar.dart';
import 'calendar_providers.dart';
import 'month_grid.dart';
import 'phone_feed_screen.dart';

/// Opens the calendar, at the month of [day] with what is on it when one is given.
Future<void> openCalendar(BuildContext context, {String? day}) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: CalendarScreen(day: day)),
  ),
);

/// The screen of the navigation entry `calendar`: the days money comes and goes, a month at a time.
class CalendarScreen extends ConsumerWidget {
  const CalendarScreen({super.key, this.day});

  final String? day;

  @override
  Widget build(BuildContext context, WidgetRef ref) => ref.watch(canProvider('calendar.view'))
      // What was chosen in one workspace says nothing in the next.
      ? _Calendar(key: ValueKey(ref.watch(workOwnerProvider)), day: day)
      : AppPage(
          title: context.t('calendar.title'),
          children: [EmptyState(message: context.t('error.forbidden'))],
        );
}

class _Calendar extends ConsumerStatefulWidget {
  const _Calendar({super.key, required this.day});

  final String? day;

  @override
  ConsumerState<_Calendar> createState() => _CalendarState();
}

class _CalendarState extends ConsumerState<_Calendar> {
  /// The day whose entries are listed.
  late String? _day = widget.day;

  /// Null while the page shows the month it is.
  late String? _chosen = _day == null ? null : monthOf(_day!);
  bool _showsAll = false;

  /// The month it is in the workspace, once an answer said so. Until then the phone's.
  String? _now;
  final _list = GlobalKey();

  void _show(String month, String now) => setState(() {
    _chosen = month == now ? null : month;
    _day = null;
    _showsAll = false;
  });

  /// The same day once more takes the choice back.
  void _choose(String day) {
    setState(() => _day = _day == day ? null : day);
    if (_day != null) _bringUpTheList();
  }

  /// On a low screen the list under the month may be out of sight.
  void _bringUpTheList() => WidgetsBinding.instance.addPostFrameCallback((_) {
    final list = _list.currentContext?.findRenderObject();
    final scroll = mounted ? PrimaryScrollController.maybeOf(context) : null;
    if (list == null || scroll == null || !scroll.hasClients) return;
    final position = scroll.position;
    final to = math.min(RenderAbstractViewport.of(list).getOffsetToReveal(list, 0.6).offset, position.maxScrollExtent);
    if (to > position.pixels) {
      unawaited(position.animateTo(to, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
    }
  });

  @override
  Widget build(BuildContext context) {
    final phone = ref.watch(phoneMonthProvider);
    var month = _chosen ?? _now ?? phone;
    var calendar = ref.watch(calendarProvider(month));
    if (calendar.value case (:final value, stale: false)) _now = monthOf(value.today);
    final now = _now ?? phone;
    if (_chosen == null && month != now) {
      // The month changed already in the workspace, or not yet.
      month = now;
      calendar = ref.watch(calendarProvider(month));
    }
    final shown = month;
    void retry() => ref.invalidate(calendarLoaderProvider(shown));
    final after = addMonths(month, 1);
    final hasAfter = after.compareTo(addMonths(now, monthsAhead)) <= 0;
    final words = AheadWords.of(
      context.strings,
      ref,
      today: calendar.value?.value.today ?? '$now-01',
      isOld: calendar.value?.stale ?? true,
    );
    return AppPage(
      title: context.t('calendar.title'),
      actions: const [EyeAction()],
      onRefresh: () => ref.read(calendarLoaderProvider(shown).notifier).refresh(),
      // In one piece: a list would not know where the days under the month are.
      children: [
        Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _MonthRow(
              name: words.month(month),
              onBefore: () => _show(addMonths(shown, -1), now),
              onAfter: hasAfter ? () => _show(after, now) : null,
              onNow: month == now ? null : () => _show(now, now),
            ),
            if (ref.watch(canProvider('calendar.create')))
              Align(
                alignment: AlignmentDirectional.centerStart,
                child: Padding(
                  padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
                  child: AppButton(
                    key: const Key('to-phone'),
                    label: context.t('calendar.to_phone'),
                    icon: LucideIcons.calendarPlus,
                    kind: AppButtonKind.secondary,
                    expand: false,
                    onPressed: () => unawaited(openPhoneFeeds(context)),
                  ),
                ),
              ),
            const SectionGap(),
            ...switch (calendar) {
              AsyncValue(value: final answer?) => _month(answer, month: month, now: now, words: words, onRetry: retry),
              AsyncValue(:final error?) => [LoadError(error, onRetry: retry)],
              _ => [const LoadingBlocks(rows: 3, rowHeight: 112)],
            },
          ],
        ),
      ],
    );
  }

  List<Widget> _month(
    Loaded<CalendarMonth> answer, {
    required String month,
    required String now,
    required AheadWords words,
    required VoidCallback onRetry,
  }) {
    final (value: CalendarMonth(:days, :today, :stillIn, :stillOut, :missingCurrencies), :stale) = answer;
    final canAdd = ref.watch(canAddScheduledProvider);
    final hasAfter = addMonths(month, 1).compareTo(addMonths(now, monthsAhead)) <= 0;
    return [
      if (stale) OfflineNotice(onRetry: onRetry),
      if (month.compareTo(now) >= 0 && days.isNotEmpty) ...[
        _Still(moneyIn: stillIn, moneyOut: stillOut),
        const SectionGap(),
      ],
      if (missingCurrencies.isNotEmpty) ...[
        StatusText(words.missingText(missingCurrencies), key: const Key('calendar-missing')),
        const SectionGap(),
      ],
      MonthGrid(
        month: month,
        days: days,
        words: words,
        chosen: _day,
        onChoose: _choose,
        onBefore: () => _show(addMonths(month, -1), now),
        onAfter: hasAfter ? () => _show(addMonths(month, 1), now) : null,
      ),
      const SectionGap(),
      if (days.isEmpty && _day == null)
        EmptyState(
          message: context.t(canAdd ? 'calendar.empty' : 'calendar.empty_viewer', {'month': words.month(month)}),
          actionLabel: canAdd ? context.t('calendar.add') : null,
          actionIcon: LucideIcons.plus,
          onAction: canAdd ? () => unawaited(addScheduled(context)) : null,
        )
      else
        _days(days, month: month, now: now, today: today, words: words),
    ];
  }

  /// One day, what is next, or the whole month.
  Widget _days(
    List<CalendarDay> days, {
    required String month,
    required String now,
    required String today,
    required AheadWords words,
  }) {
    final day = _day;
    final isNext = month == now && !_showsAll;
    final listed = [
      ...days.where(
        (one) => day != null
            ? one.on == day
            : isNext
            ? one.on.compareTo(today) >= 0
            : true,
      ),
    ];
    final entries = [
      for (final one in listed)
        for (final entry in one.entries)
          MovementRow(
            key: ValueKey('${entry.id} ${entry.on}'),
            entry,
            words: words,
            date: day == null ? words.weekday(one.on) : null,
          ),
    ];
    final strings = context.strings;
    return Column(
      key: _list,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Semantics(
          liveRegion: true,
          child: SectionTitle(
            key: const Key('day-list'),
            title: day != null
                ? words.weekday(day)
                : isNext
                ? strings.t('calendar.next')
                : strings.t('calendar.days_of', {'month': words.month(month)}),
            actionLabel: day != null || (isNext && listed.length < days.length)
                ? strings.t('calendar.whole_month')
                : null,
            onAction: () => setState(() {
              _day = null;
              _showsAll = true;
            }),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (entries.isEmpty)
          Text(
            strings.t(day != null ? 'calendar.day_empty' : 'calendar.rest_done'),
            style: AppText.body.copyWith(color: AppColors.muted),
          )
        else
          AppListCard(children: entries),
        for (final one in listed)
          if (one.more > 0) _More(one, today: today, name: day == null ? words.day(one.on) : null),
      ],
    );
  }
}

/// The month of the page, with the one before and the one after.
class _MonthRow extends StatelessWidget {
  const _MonthRow({required this.name, required this.onBefore, required this.onAfter, required this.onNow});

  final String name;
  final VoidCallback onBefore;
  final VoidCallback? onAfter;
  final VoidCallback? onNow;

  @override
  Widget build(BuildContext context) => Wrap(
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
            label: context.t('calendar.month.before'),
            onPressed: onBefore,
          ),
          Flexible(
            child: Semantics(
              liveRegion: true,
              child: Text(name, key: const Key('month'), style: AppText.rowTitle),
            ),
          ),
          if (onAfter != null)
            AppIconButton(
              key: const Key('month-after'),
              icon: LucideIcons.chevronRightDir,
              label: context.t('calendar.month.after'),
              onPressed: onAfter,
            ),
        ],
      ),
      if (onNow != null)
        AppButton(
          key: const Key('month-now'),
          label: context.t('calendar.month.now'),
          kind: AppButtonKind.text,
          expand: false,
          onPressed: onNow,
        ),
    ],
  );
}

/// What is still to come in the month.
class _Still extends StatelessWidget {
  const _Still({required this.moneyIn, required this.moneyOut});

  final Money moneyIn;
  final Money moneyOut;

  @override
  Widget build(BuildContext context) {
    Widget tile(String key, Money amount, MoneySign sign) => Expanded(
      child: MergeSemantics(
        child: StatTile(
          key: Key(key),
          label: context.t('calendar.${key.replaceAll('-', '_')}'),
          child: MoneyText(amount, sign: sign, style: AppText.statFigure),
        ),
      ),
    );
    return Row(
      spacing: AppSpacing.md,
      children: [
        tile('still-in', moneyIn, moneyIn.amount == 0 ? MoneySign.none : MoneySign.incoming),
        tile('still-out', moneyOut, MoneySign.none),
      ],
    );
  }
}

/// That a day has more than the answer names. What was recorded is in the transactions; what is to come is nowhere else.
class _More extends ConsumerWidget {
  const _More(this.day, {required this.today, required this.name});

  final CalendarDay day;
  final String today;
  final String? name;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final text = context.t('calendar.day_more', {'count': day.more});
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
      child: Wrap(
        key: ValueKey('more-${day.on}'),
        spacing: AppSpacing.md,
        crossAxisAlignment: WrapCrossAlignment.center,
        children: [
          Text(name == null ? text : '$name: $text', style: AppText.caption),
          if (day.on.compareTo(today) <= 0 && ref.watch(canProvider('transactions.view')))
            AppButton(
              label: context.t('calendar.day_see'),
              kind: AppButtonKind.text,
              expand: false,
              onPressed: () => unawaited(openTransactions(context, TransactionQuery(from: day.on, to: day.on))),
            ),
        ],
      ),
    );
  }
}
