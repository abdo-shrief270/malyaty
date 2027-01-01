import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show Loaded, isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, FilterChips, FilterChoice, LoadError, OfflineNotice, OwnerGuard;
import '../domain/forecast.dart';
import '../domain/scenario.dart';
import 'balance_chart.dart';
import 'forecast_providers.dart';
import 'scenario_card.dart';
import 'words.dart';
import 'worked_out.dart';

/// Opens what is ahead: the lowest the balance gets, the balance day by day and what would change it. [toWorkedOut] goes
/// to how "You can spend" is worked out.
Future<void> openAhead(BuildContext context, {bool toWorkedOut = false}) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: AheadScreen(toWorkedOut: toWorkedOut)),
  ),
);

/// The screen of the navigation entry `forecast`.
class AheadScreen extends ConsumerWidget {
  const AheadScreen({super.key, this.toWorkedOut = false});

  final bool toWorkedOut;

  @override
  Widget build(BuildContext context, WidgetRef ref) => ref.watch(canSeeAheadProvider)
      // What was chosen in one workspace says nothing in the next.
      ? _Ahead(key: ValueKey(ref.watch(workOwnerProvider)), toWorkedOut: toWorkedOut)
      : AppPage(
          title: context.t('forecast.title'),
          children: [EmptyState(message: context.t('forecast.no_access'))],
        );
}

class _Ahead extends ConsumerStatefulWidget {
  const _Ahead({super.key, required this.toWorkedOut});

  final bool toWorkedOut;

  @override
  ConsumerState<_Ahead> createState() => _AheadState();
}

class _AheadState extends ConsumerState<_Ahead> {
  static const _spans = [3, 6, 12];

  int _months = 3;

  /// The one of what was tried that is in the chart.
  String? _chosen;
  bool _isTable = false;
  final _workedOut = GlobalKey();
  late bool _hasToGo = widget.toWorkedOut;

  Future<void> _refresh() => Future.wait([
    ref.read(forecastLoaderProvider(_months).notifier).refresh(),
    ref.read(safeLoaderProvider.notifier).refresh(),
    if (ref.read(canSeeScenariosProvider)) ref.read(scenariosLoaderProvider(_months).notifier).refresh(),
  ]);

  /// Once what stands above it has its height.
  void _goToWorkedOut() {
    _hasToGo = false;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (_workedOut.currentContext case final part?) unawaited(Scrollable.ensureVisible(part));
    });
  }

  @override
  Widget build(BuildContext context) {
    final forecast = ref.watch(forecastProvider(_months));
    final canTry = ref.watch(canSeeScenariosProvider);
    final scenarios = canTry ? ref.watch(scenariosProvider(_months)) : null;
    final chosen = scenarios?.value?.value.where((scenario) => scenario.id == _chosen).firstOrNull;
    final query = (id: chosen?.id ?? '', months: _months);
    final view = chosen == null ? null : ref.watch(scenarioViewProvider(query));
    if (_hasToGo && !forecast.isLoading && !(scenarios?.isLoading ?? false) && !ref.watch(safeProvider).isLoading) {
      _goToWorkedOut();
    }
    final answer = forecast.value;
    final isOld = answer != null && answer.stale;
    return AppPage(
      title: context.t('forecast.title'),
      actions: const [EyeAction()],
      onRefresh: _refresh,
      // In one piece: a list would not know where its end is.
      children: [
        Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            FilterChips(
              label: context.t('forecast.spans.label'),
              children: [
                for (final span in _spans)
                  FilterChoice(
                    key: ValueKey('span-$span'),
                    label: context.t('forecast.spans.$span'),
                    selected: span == _months,
                    onTap: () => setState(() => _months = span),
                  ),
              ],
            ),
            const SectionGap(),
            if (answer != null) ...[
              if (isOld) OfflineNotice(onRetry: () => unawaited(_refresh())),
              _LowestPart(answer),
              const SectionGap(),
              _DayByDay(
                answer.value,
                view: view?.value?.value,
                isOld: isOld || (view?.value?.stale ?? false),
                name: chosen?.name,
                hasFailed: view != null && view.hasError && view.value == null,
                onRetry: () => ref.invalidate(scenarioViewLoaderProvider(query)),
                isTable: _isTable,
                onTable: () => setState(() => _isTable = !_isTable),
              ),
            ] else if (forecast.hasError)
              LoadError(forecast.error!, onRetry: () => ref.invalidate(forecastLoaderProvider(_months)))
            else
              const LoadingBlocks(rows: 3, rowHeight: 112),
            // Who may only look sees it once there is something to look at.
            if (scenarios != null &&
                (ref.watch(canProvider('planning.create')) || (scenarios.value?.value.isNotEmpty ?? true))) ...[
              const SectionGap(),
              ScenarioCard(
                scenarios: scenarios,
                months: _months,
                forecast: answer,
                chosenId: chosen?.id,
                onChoose: (id) => setState(() => _chosen = id),
              ),
            ],
            const SectionGap(),
            WorkedOutCard(key: _workedOut),
          ],
        ),
      ],
    );
  }
}

class _LowestPart extends ConsumerWidget {
  const _LowestPart(this.answer);

  final Loaded<Forecast> answer;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final (value: Forecast(:lowest, :today, :missingCurrencies), :stale) = answer;
    final words = AheadWords.of(context.strings, ref, today: today, isOld: stale);
    return Column(
      key: const Key('lowest'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          context.t(lowest.balance.isNegative ? 'forecast.lowest.short' : 'forecast.lowest.title'),
          style: AppText.heroLabel,
        ),
        MoneyText(lowest.balance, sign: MoneySign.none, style: AppText.heroFigure),
        Text(words.lowestText(lowest), style: AppText.body.copyWith(color: AppColors.muted)),
        if (missingCurrencies.isNotEmpty)
          StatusText(words.missingText(missingCurrencies), key: const Key('forecast-missing')),
      ],
    );
  }
}

/// The chart, and the same numbers month by month.
class _DayByDay extends ConsumerWidget {
  const _DayByDay(
    this.forecast, {
    required this.view,
    required this.isOld,
    required this.name,
    required this.hasFailed,
    required this.onRetry,
    required this.isTable,
    required this.onTable,
  });

  final Forecast forecast;

  /// With what is tried. Null while nothing is, and until its answer comes.
  final ScenarioView? view;
  final bool isOld;
  final String? name;
  final bool hasFailed;
  final VoidCallback onRetry;
  final bool isTable;
  final VoidCallback onTable;

  /// "16,300 on 26 Mar"; the words over the grid say in which currency.
  List<ChartMark> _marks(AheadWords words, List<DayBalance> points) {
    String figure(Money amount) => '\u2066${words.format.parts(amount).number}\u2069';
    String text(Lowest lowest) =>
        words.strings.t('forecast.chart.mark', {'amount': figure(lowest.balance), 'day': words.day(lowest.on)});
    final plain = view?.lowest ?? forecast.lowest;
    final changed = view?.outcome.lowest;
    final isSame = changed == null || (changed.balance == plain.balance && changed.on == plain.on);
    return [
      (index: points.indexWhere((point) => point.on == plain.on), isSecond: false, text: text(plain)),
      // The same day is named once, and where nothing changes there is one dot.
      if (!isSame)
        (
          index: points.indexWhere((point) => point.on == changed.on),
          isSecond: true,
          text: changed.on == plain.on ? figure(changed.balance) : text(changed),
        ),
    ].where((mark) => mark.index >= 0).toList();
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = AheadWords.of(context.strings, ref, today: forecast.today, isOld: isOld);
    final view = this.view;
    final points = view?.points ?? forecast.points;
    final names = view == null || name == null
        ? null
        : (context.t('forecast.chart.as_is'), context.t('forecast.chart.with', {'name': isolate(name!)}));
    return AppCard(
      key: const Key('day-by-day'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          BalanceChart(
            points: points,
            words: words,
            label: context.t('forecast.chart.title'),
            second: view?.withChanges,
            names: names,
            marks: _marks(words, points),
            head: (context, unit) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                SectionTitle(title: context.t('forecast.chart.title')),
                Text(unit, style: AppText.caption),
              ],
            ),
          ),
          if (hasFailed) ...[
            const SizedBox(height: AppSpacing.md),
            NoticeCard(
              key: const Key('scenario-failed'),
              message: context.t('forecast.chart.no_second'),
              actionLabel: context.t('common.try_again'),
              onAction: onRetry,
            ),
          ],
          const SizedBox(height: AppSpacing.md),
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: AppButton(
              key: const Key('as-table'),
              label: context.t(isTable ? 'forecast.table.hide' : 'forecast.table.show'),
              icon: LucideIcons.table,
              kind: AppButtonKind.secondary,
              expand: false,
              onPressed: onTable,
            ),
          ),
          if (isTable) ...[
            const SizedBox(height: AppSpacing.md),
            _MonthTable(forecast, words: words, view: view, name: names?.$2),
          ],
        ],
      ),
    );
  }
}

/// A row for each month: what comes in, what goes out, and what is there on its last day.
class _MonthTable extends StatelessWidget {
  const _MonthTable(this.forecast, {required this.words, required this.view, required this.name});

  final Forecast forecast;
  final AheadWords words;
  final ScenarioView? view;
  final String? name;

  Money? _changed(String month) {
    final view = this.view;
    final last = view?.points.lastIndexWhere((point) => point.on.startsWith(month)) ?? -1;
    return last < 0 ? null : view!.withChanges[last];
  }

  /// The day it ends on, for a month that is not seen to its end.
  String? _endOf(String month) {
    final last = forecast.points.lastOrNull?.on;
    if (last == null || !last.startsWith(month)) return null;
    return DateTime.parse('${last}T00:00:00Z').add(const Duration(days: 1)).day == 1 ? null : last;
  }

  String _named(AppStrings strings, String month, {required bool isShort}) => switch (_endOf(month)) {
    final day? => strings.t('forecast.table.until', {'day': isShort ? words.day(day) : words.longDay(day)}),
    null => isShort ? words.shortMonth(month) : words.month(month),
  };

  Widget _row(List<Widget> cells) => Padding(
    padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.sm),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.end,
      children: [
        for (final (index, cell) in cells.indexed) ...[
          if (index > 0) const SizedBox(width: AppSpacing.sm),
          Expanded(flex: index == 0 ? 5 : 4, child: cell),
        ],
      ],
    ),
  );

  @override
  Widget build(BuildContext context) {
    final strings = context.strings;
    final format = words.format.format;
    final heads = [
      strings.t('forecast.table.month'),
      strings.t('forecast.table.in'),
      strings.t('forecast.table.out'),
      strings.t('forecast.table.end'),
      ?name,
    ];
    Widget figure(Money amount, {bool isStrong = false}) => Align(
      alignment: AlignmentDirectional.centerEnd,
      child: MoneyText(
        amount,
        showCurrency: false,
        style: AppText.rowAmount.copyWith(fontSize: 14.5, fontWeight: isStrong ? FontWeight.w700 : FontWeight.w400),
      ),
    );
    return Semantics(
      key: const Key('forecast-table'),
      container: true,
      explicitChildNodes: true,
      label: strings.t('forecast.table.label'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // They are all in one currency, which stands once above them.
          ExcludeSemantics(
            child: Text(words.format.currencyLabel(forecast.inAccounts.currency), style: AppText.caption),
          ),
          ExcludeSemantics(
            child: _row([
              for (final (index, head) in heads.indexed)
                Text(
                  head,
                  maxLines: 3,
                  overflow: TextOverflow.ellipsis,
                  textAlign: index == 0 ? TextAlign.start : TextAlign.end,
                  style: AppText.caption,
                ),
            ]),
          ),
          for (final row in forecast.months) ...[
            const Divider(),
            Semantics(
              key: ValueKey('month-${row.month}'),
              container: true,
              label: [
                _named(strings, row.month, isShort: false),
                '${heads[1]} ${format(row.moneyIn)}',
                '${heads[2]} ${format(row.moneyOut)}',
                '${heads[3]} ${format(row.balance)}',
                if (_changed(row.month) case final changed? when name != null) '$name ${format(changed)}',
              ].join(strings.t('common.list_separator')),
              excludeSemantics: true,
              child: _row([
                Text(_named(strings, row.month, isShort: true), style: AppText.body),
                figure(row.moneyIn),
                figure(row.moneyOut),
                figure(row.balance, isStrong: true),
                if (name != null)
                  if (_changed(row.month) case final changed?)
                    figure(changed, isStrong: true)
                  else
                    const SizedBox.shrink(),
              ]),
            ),
          ],
        ],
      ),
    );
  }
}
