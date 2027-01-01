import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show TransactionQuery, openTransactions;
import '../domain/report_query.dart';
import 'reports_providers.dart';

/// Around a page or a sheet about one workspace: it closes when the user or the workspace changes.
class OwnerGuard extends ConsumerStatefulWidget {
  const OwnerGuard({super.key, required this.child, this.isSheet = false});

  final Widget child;

  /// A sheet closes alone, without an answer. A page closes with everything that was opened on the way to it.
  final bool isSheet;

  @override
  ConsumerState<OwnerGuard> createState() => _OwnerGuardState();
}

class _OwnerGuardState extends ConsumerState<OwnerGuard> {
  late final String _owner = ref.read(reportsOwnerProvider);
  bool _left = false;

  void _leave() {
    if (_left) return;
    _left = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final route = ModalRoute.of(context);
      if (route == null || !route.isActive) return;
      final navigator = Navigator.of(context);
      widget.isSheet ? navigator.removeRoute(route) : navigator.popUntil((route) => route.isFirst);
    });
  }

  @override
  Widget build(BuildContext context) {
    if (ref.watch(reportsOwnerProvider) != _owner) _leave();
    return switch ((_left, widget.isSheet)) {
      (false, _) => widget.child,
      (true, true) => const SizedBox.shrink(),
      (true, false) => const Scaffold(body: SizedBox.shrink()),
    };
  }
}

// Words -------------------------------------------------------------------------------------------------------------

/// The sentence for a report that did not come. What the API says of a filter that is gone, or of a period that is too
/// long, says more than "check what you entered".
String reportFailureMessage(AppStrings strings, Object error) => error is ValidationFailure && error.fields.isNotEmpty
    ? error.first(error.fields.keys.first)!
    : failureMessage(strings, error);

/// `Dec 5`, or with the year.
String _day(AppStrings strings, DateTime day, {bool withYear = true}) => withYear
    ? formatDay(strings, day)
    : strings.t('reports.day', {'day': day.day, 'month': strings.t('date.month.${day.month}')});

/// `Dec 2026`
String monthName(AppStrings strings, DateTime day, {bool withYear = true}) {
  final month = strings.t('date.month.${day.month}');
  return withYear ? '$month ${day.year}' : month;
}

bool _isWholeMonth(DateTime from, DateTime to) =>
    from.day == 1 &&
    from.year == to.year &&
    from.month == to.month &&
    DateTime.utc(to.year, to.month, to.day + 1).day == 1;

/// Days inside a sentence: "from Nov 1 to Nov 22, 2026", "in Nov 2026", "on Nov 5, 2026".
String daysInWords(AppStrings strings, Days days) {
  final (from, to) = (DateTime.tryParse(days.from), DateTime.tryParse(days.to));
  if (from == null || to == null) return '';
  if (from == to) return strings.t('reports.days.one', {'day': _day(strings, from)});
  if (_isWholeMonth(from, to)) return strings.t('reports.days.month', {'month': monthName(strings, from)});
  return strings.t('reports.days.range', {
    'from': _day(strings, from, withYear: from.year != to.year),
    'to': _day(strings, to),
  });
}

/// The period inside a sentence: "this month", "from Dec 3 to Dec 9, 2026".
String periodInWords(AppStrings strings, ReportPeriod period) => period.choice == PeriodChoice.own
    ? daysInWords(strings, (from: period.from, to: period.to))
    : strings.t('reports.period.${period.choice.name}_in');

/// The name of a period where it is chosen: "This month", or its days.
String periodName(AppStrings strings, ReportPeriod period) {
  if (period.choice != PeriodChoice.own) return strings.t('reports.period.${period.choice.name}');
  final from = formatIsoDay(strings, period.from);
  return period.from == period.to ? from : '$from – ${formatIsoDay(strings, period.to)}';
}

/// What a bucket is called in a list: "Dec 2026", or the days of a week.
String bucketName(AppStrings strings, ReportInterval interval, Days days) {
  final (from, to) = (DateTime.tryParse(days.from), DateTime.tryParse(days.to));
  if (from == null || to == null) return '';
  if (interval == ReportInterval.month) return monthName(strings, from);
  if (from == to) return _day(strings, from);
  return '${_day(strings, from, withYear: from.year != to.year)} – ${_day(strings, to)}';
}

/// Its short name under a picture. [withYear] where a month comes more than once.
String bucketMark(AppStrings strings, ReportInterval interval, Days days, {required bool withYear}) {
  final from = DateTime.tryParse(days.from);
  if (from == null) return '';
  return interval == ReportInterval.month
      ? monthName(strings, from, withYear: withYear)
      : _day(strings, from, withYear: withYear);
}

/// Says that a bucket is not a whole month or week, or that it is still running. Null for a whole one that is over.
String? bucketNote(
  AppStrings strings,
  ReportInterval interval,
  Days days, {
  required bool isPartial,
  required String today,
}) {
  if (isPartial) {
    return interval == ReportInterval.week
        ? strings.t('reports.bucket.part_week')
        : strings.t('reports.bucket.part_month', {'days': daysInWords(strings, days)});
  }
  return days.to.compareTo(today) >= 0 ? strings.t('reports.bucket.running') : null;
}

/// Hundredths of a percent with one decimal, which is left out when it is zero: "64.4%", "50%". What rounds to nothing is
/// "less than 0.1%".
String shareText(AppStrings strings, int share, {required bool isZero}) {
  final tenths = (share + 5) ~/ 10;
  if (tenths == 0 && !isZero) return strings.t('reports.share.tiny');
  final decimal = tenths % 10;
  return '\u2066${tenths ~/ 10}${decimal == 0 ? '' : '.$decimal'}%\u2069';
}

/// An amount inside a sentence. The currency stays on the line of its number.
String amountInWords(WidgetRef ref, Money money, {MoneySign sign = MoneySign.auto}) =>
    ref.watch(moneyFormatterProvider).format(money, sign: sign).replaceAll(' ', '\u00A0');

// The way to the transactions ---------------------------------------------------------------------------------------

/// Whether the member can look at the list of transactions.
bool canOpenEntries(WidgetRef ref) =>
    ref.watch(canProvider('transactions.view')) &&
    (ref.watch(capabilitiesProvider).value?.nav.any((entry) => entry.key == 'transactions') ?? false);

/// Opens the transactions behind [amount]. Null when there are none, or when the member cannot see the list.
VoidCallback? entriesAction(BuildContext context, WidgetRef ref, Money amount, TransactionQuery query) =>
    amount.amount == 0 || !canOpenEntries(ref) ? null : () => openTransactions(context, query);

// States ------------------------------------------------------------------------------------------------------------

/// [value] with its loading and error states. "Try again" is left out where asking once more brings the same answer.
class Loading<T> extends StatelessWidget {
  const Loading({super.key, required this.value, required this.onRetry, required this.builder, this.rows = 4});

  final AsyncValue<T> value;
  final VoidCallback onRetry;
  final Widget Function(BuildContext context, T value) builder;
  final int rows;

  @override
  Widget build(BuildContext context) => switch (value) {
    AsyncValue(:final value?) => builder(context, value),
    AsyncValue(:final error?) => ErrorState(
      message: reportFailureMessage(context.strings, error),
      onRetry: error is ForbiddenFailure || error is ValidationFailure ? null : onRetry,
    ),
    _ => LoadingBlocks(rows: rows),
  };
}

// Choices -----------------------------------------------------------------------------------------------------------

/// Choices side by side, one word each. [label] names the group for a screen reader.
class ChoiceGroup extends StatelessWidget {
  const ChoiceGroup({super.key, required this.label, required this.children});

  final String label;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Semantics(
    container: true,
    explicitChildNodes: true,
    label: label,
    child: Wrap(spacing: AppSpacing.sm, children: children),
  );
}

class ChoiceChipButton extends StatelessWidget {
  const ChoiceChipButton({
    super.key,
    required this.label,
    required this.onTap,
    this.selected,
    this.icon,
    this.isHighlighted = false,
  });

  final String label;

  /// Null for a button that opens more choices.
  final bool? selected;
  final IconData? icon;

  /// Something is chosen behind it.
  final bool isHighlighted;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final isOn = (selected ?? false) || isHighlighted;
    final color = isOn ? AppColors.primaryStrong : AppColors.ink;
    return Semantics(
      button: true,
      selected: selected,
      inMutuallyExclusiveGroup: selected == null ? null : true,
      child: TouchArea(
        onTap: onTap,
        child: Material(
          color: isOn ? AppColors.primarySoft : AppColors.surface,
          borderRadius: BorderRadius.circular(AppRadius.pill),
          clipBehavior: Clip.antiAlias,
          child: InkWell(
            onTap: onTap,
            child: ConstrainedBox(
              constraints: const BoxConstraints(minWidth: AppSpacing.touch, minHeight: AppSpacing.chip),
              child: Padding(
                padding: const EdgeInsetsDirectional.symmetric(horizontal: 14, vertical: 4),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    if (icon != null)
                      Padding(
                        padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
                        child: Icon(icon, size: 18, color: color),
                      ),
                    Flexible(
                      child: Text(label, style: AppText.status.copyWith(color: color)),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// A row that shows what was picked and opens the choice. With [onClear] it can be taken off again.
class PickRow extends StatelessWidget {
  const PickRow({
    super.key,
    required this.title,
    required this.value,
    required this.none,
    required this.onPick,
    this.onClear,
  });

  final String title;

  /// Null when nothing is picked: [none] is shown.
  final String? value;
  final String none;
  final VoidCallback onPick;
  final VoidCallback? onClear;

  @override
  Widget build(BuildContext context) => InkWell(
    onTap: onPick,
    child: ConstrainedBox(
      constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
      child: Padding(
        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(title, style: AppText.caption),
                  Text(
                    value ?? none,
                    style: value == null ? AppText.body.copyWith(color: AppColors.muted) : AppText.rowTitle,
                  ),
                ],
              ),
            ),
            if (value != null && onClear != null)
              IconButton(
                tooltip: context.t('reports.filter.clear_one', {'name': title}),
                constraints: const BoxConstraints.tightFor(width: AppSpacing.iconButton, height: AppSpacing.iconButton),
                icon: const Icon(LucideIcons.x, size: 20, color: AppColors.muted),
                onPressed: onClear,
              )
            else
              const Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted),
          ],
        ),
      ),
    ),
  );
}

// Numbers -----------------------------------------------------------------------------------------------------------

/// The sentence a report starts with, and what stands under it.
class Lead extends StatelessWidget {
  const Lead(this.sentence, {super.key, this.more});

  final String sentence;
  final String? more;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Semantics(
        header: true,
        liveRegion: true,
        child: Text(sentence, key: const Key('report-sentence'), style: AppText.workspaceName),
      ),
      if (more != null)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.xs),
          child: Text(
            more!,
            key: const Key('report-more'),
            style: AppText.body.copyWith(color: AppColors.muted),
          ),
        ),
    ],
  );
}

/// Whether [width] has room for words and an amount side by side with the text size of the phone.
bool isWide(BuildContext context, double width) => width / MediaQuery.textScalerOf(context).scale(1) >= 270;

/// A line of a statement: what it is, and the amount at the end, or under it where there is no room. With [onTap] it
/// leads to what is behind the number.
class AmountLine extends StatelessWidget {
  const AmountLine({
    super.key,
    required this.label,
    required this.amount,
    this.hint,
    this.sign = MoneySign.auto,
    this.isTotal = false,
    this.onTap,
  });

  final String label;
  final Money amount;

  /// What the line means, under it.
  final String? hint;
  final MoneySign sign;
  final bool isTotal;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final words = Row(
      children: [
        Flexible(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(label, style: isTotal ? AppText.rowTitle : AppText.body),
              if (hint != null) Text(hint!, style: AppText.caption),
            ],
          ),
        ),
        if (onTap != null) const _More(),
      ],
    );
    final figure = MoneyText(
      amount,
      sign: sign,
      style: isTotal ? AppText.rowAmount : AppText.rowAmount.copyWith(fontSize: 16, fontWeight: FontWeight.w600),
    );
    final line = LayoutBuilder(
      builder: (context, constraints) => ConstrainedBox(
        constraints: BoxConstraints(minHeight: onTap == null ? 36 : AppSpacing.touch),
        child: isWide(context, constraints.maxWidth)
            ? Row(
                children: [
                  Expanded(child: words),
                  const SizedBox(width: AppSpacing.md),
                  ConstrainedBox(
                    constraints: BoxConstraints(maxWidth: constraints.maxWidth * 0.5),
                    child: figure,
                  ),
                ],
              )
            : Column(
                mainAxisAlignment: MainAxisAlignment.center,
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [words, figure],
              ),
      ),
    );
    return MergeSemantics(
      child: onTap == null ? line : InkWell(onTap: onTap, child: line),
    );
  }
}

/// The small arrow of a number that leads on.
class _More extends StatelessWidget {
  const _More();

  @override
  Widget build(BuildContext context) => const Padding(
    padding: EdgeInsetsDirectional.only(start: AppSpacing.xs),
    child: Icon(LucideIcons.chevronRightDir, size: 16, color: AppColors.muted),
  );
}

/// In, out and the difference as lines. [only] keeps the one side a category belongs to.
class InAndOutLines extends ConsumerWidget {
  const InAndOutLines({
    super.key,
    required this.income,
    required this.expense,
    required this.net,
    this.only,
    this.onIncome,
    this.onExpense,
  });

  final Money income;
  final Money expense;
  final Money net;

  /// `true` for what came in, `false` for what went out, null for both.
  final bool? only;
  final VoidCallback? onIncome;
  final VoidCallback? onExpense;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      if (only != false)
        AmountLine(
          key: const Key('line-in'),
          label: context.t('reports.in'),
          amount: income,
          sign: income.amount == 0 ? MoneySign.none : MoneySign.incoming,
          onTap: onIncome,
        ),
      if (only != true)
        AmountLine(
          key: const Key('line-out'),
          label: context.t('reports.out'),
          amount: expense,
          sign: MoneySign.none,
          onTap: onExpense,
        ),
      if (only == null) AmountLine(key: const Key('line-net'), label: context.t('reports.net'), amount: net),
    ],
  );
}
