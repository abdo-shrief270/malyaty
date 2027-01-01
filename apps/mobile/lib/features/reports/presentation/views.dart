import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart' show currencyName;
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryKind;
import '../../transactions/transactions_feature.dart' show TransactionType;
import '../domain/report.dart';
import '../domain/report_query.dart';
import 'category_rows.dart';
import 'columns.dart';
import 'parts.dart';
import 'reports_providers.dart';

/// How [now] compares with [before] of the days [days], in words: "That is EGP 800 less than you spent from Nov 1 to
/// Nov 22, 2026." Null while amounts are hidden, because it tells which way they go, and between two currencies. The
/// difference is of two whole numbers in one currency; there is no percentage, and nothing to divide by. [words] is the
/// beginning of the keys of the four sentences.
String? comparisonInWords(
  BuildContext context,
  WidgetRef ref, {
  required String words,
  required Money now,
  required Money before,
  required Days days,
}) {
  if (ref.watch(balanceHiddenProvider) || now.currency != before.currency) return null;
  final difference = now.amount - before.amount;
  final how = before.amount == 0
      ? 'nothing'
      : difference == 0
      ? 'same'
      : difference < 0
      ? 'less'
      : 'more';
  return context.t('${words}_$how', {
    'amount': amountInWords(ref, Money(difference, now.currency), sign: MoneySign.none),
    'days': daysInWords(context.strings, days),
  });
}

TransactionType _typeOf(CategoryKind kind) =>
    kind == CategoryKind.income ? TransactionType.income : TransactionType.expense;

/// "You spent EGP 12,430 this month."
String _spentInWords(BuildContext context, WidgetRef ref, CategoryKind kind, Money total, ReportPeriod period) =>
    context.t(total.amount == 0 ? 'reports.${kind.name}_none' : 'reports.${kind.name}_sum', {
      'amount': amountInWords(ref, total),
      'period': periodInWords(context.strings, period),
    });

/// Where it went, by category.
class CategoryView extends ConsumerWidget {
  const CategoryView({super.key, required this.report, required this.query});

  final CategoryReport report;
  final ReportQuery query;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      Lead(
        _spentInWords(context, ref, report.kind, report.total, query.period),
        more: comparisonInWords(
          context,
          ref,
          words: 'reports.compare.${report.kind.name}',
          now: report.total,
          before: report.previousTotal,
          days: report.previousDays,
        ),
      ),
      const SectionGap(),
      if (report.entries.isEmpty)
        EmptyState(message: context.t('reports.empty'))
      else
        AppListCard(
          children: [
            for (final entry in report.entries)
              CategoryRow(
                key: ValueKey('entry-${entry.category?.id}'),
                entry: entry,
                query: query,
                type: _typeOf(report.kind),
                days: report.days,
              ),
          ],
        ),
    ],
  );
}

/// The buckets that have begun: a period can go on after today, where nothing is recorded yet.
List<Bucket<T>> _begun<T>(List<Bucket<T>> buckets, String today) {
  final begun = [...buckets.where((bucket) => bucket.days.from.compareTo(today) <= 0)];
  return begun.isEmpty ? buckets : begun;
}

/// Buckets as cards, the latest first, a few at a time.
class _Buckets<T> extends StatefulWidget {
  const _Buckets({super.key, required this.buckets, required this.atOnce, required this.builder});

  final List<Bucket<T>> buckets;
  final int atOnce;
  final Widget Function(BuildContext context, Bucket<T> bucket) builder;

  @override
  State<_Buckets<T>> createState() => _BucketsState<T>();
}

class _BucketsState<T> extends State<_Buckets<T>> {
  late int _shown = widget.atOnce;

  @override
  Widget build(BuildContext context) {
    final latest = widget.buckets.reversed.take(_shown).toList();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppListCard(
          children: [
            for (final bucket in latest)
              Padding(
                key: ValueKey('bucket-${bucket.days.from}'),
                padding: const EdgeInsetsDirectional.symmetric(
                  horizontal: AppSpacing.cardPadding,
                  vertical: AppSpacing.lg,
                ),
                child: widget.builder(context, bucket),
              ),
          ],
        ),
        if (widget.buckets.length > _shown)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.lg),
            child: AppButton(
              key: const Key('buckets-more'),
              label: context.t('common.show_more'),
              kind: AppButtonKind.secondary,
              onPressed: () => setState(() => _shown += widget.atOnce),
            ),
          ),
      ],
    );
  }
}

/// The name of a bucket over its numbers, with a word about one that is not whole.
class _BucketHead extends ConsumerWidget {
  const _BucketHead({required this.interval, required this.days, required this.isPartial});

  final ReportInterval interval;
  final Days days;
  final bool isPartial;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final today = todayOnPhone(ref.watch(clockProvider));
    final note = bucketNote(strings, interval, days, isPartial: isPartial, today: today);
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.xs),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Semantics(header: true, child: Text(bucketName(strings, interval, days), style: AppText.rowTitle)),
          if (note != null) Text(note, style: AppText.caption),
        ],
      ),
    );
  }
}

/// What came in and went out, month by month or week by week.
class TrendView extends ConsumerWidget {
  const TrendView({super.key, required this.report, required this.query});

  final TrendReport report;
  final ReportQuery query;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final hidden = ref.watch(balanceHiddenProvider);
    final TrendReport(:totals, :interval) = report;
    final buckets = _begun(report.buckets, todayOnPhone(ref.watch(clockProvider)));
    // A category belongs to one side: the other is zero because nobody asked for it.
    final kind = query.category == null ? null : query.kind;
    final bool? only = kind == null ? null : kind == CategoryKind.income;
    final period = periodInWords(strings, query.period);

    final String sentence;
    String? more;
    if (kind != null) {
      sentence = _spentInWords(context, ref, kind, only! ? totals.income : totals.expense, query.period);
    } else if (totals.isEmpty) {
      sentence = strings.t('reports.trend_none', {'period': period});
    } else {
      sentence = strings.t('reports.trend_sum', {
        'income': amountInWords(ref, totals.income),
        'expense': amountInWords(ref, totals.expense),
        'period': period,
      });
      if (!hidden) {
        final how = totals.net.amount == 0
            ? 'even'
            : totals.net.isNegative
            ? 'less'
            : 'more';
        more = strings.t('reports.trend_$how', {'amount': amountInWords(ref, totals.net, sign: MoneySign.none)});
      }
    }

    InAndOutLines lines(InAndOut figures, Days days) => InAndOutLines(
      income: figures.income,
      expense: figures.expense,
      net: figures.net,
      only: only,
      onIncome: entriesAction(context, ref, figures.income, query.entries(TransactionType.income, days)),
      onExpense: entriesAction(context, ref, figures.expense, query.entries(TransactionType.expense, days)),
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Lead(sentence, more: more),
        const SectionGap(),
        if (totals.isEmpty)
          EmptyState(message: strings.t('reports.empty'))
        else ...[
          if (!hidden) ...[
            AppCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                spacing: AppSpacing.md,
                children: [
                  if (only != false) ColourKey(color: AppColors.positive, label: strings.t('reports.picture.in')),
                  ColumnsPicture(
                    key: const Key('trend-picture'),
                    description: strings.t('reports.picture.trend_${interval.name}'),
                    aboveColor: AppColors.positive,
                    belowColor: AppColors.ink,
                    marks: [
                      for (final bucket in buckets)
                        (
                          label: bucketMark(strings, interval, bucket.days, withYear: buckets.length > 12),
                          above: bucket.figures.income.amount,
                          below: bucket.figures.expense.amount,
                        ),
                    ],
                  ),
                  if (only != true) ColourKey(color: AppColors.ink, label: strings.t('reports.picture.out')),
                ],
              ),
            ),
            const SectionGap(),
          ],
          if (buckets.length > 1) ...[
            AppCard(
              key: const Key('trend-totals'),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Semantics(header: true, child: Text(strings.t('reports.all'), style: AppText.rowTitle)),
                  lines(totals, report.days),
                ],
              ),
            ),
            const SectionGap(),
          ],
          _Buckets<InAndOut>(
            key: ValueKey(query),
            buckets: buckets,
            atOnce: 12,
            builder: (context, bucket) => Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                _BucketHead(interval: interval, days: bucket.days, isPartial: bucket.isPartial),
                lines(bucket.figures, bucket.days),
              ],
            ),
          ),
        ],
      ],
    );
  }
}

/// What the accounts had, what came in and went out, and what they have.
class CashFlowView extends ConsumerWidget {
  const CashFlowView({super.key, required this.report, required this.query});

  final CashFlowReport report;
  final ReportQuery query;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final hidden = ref.watch(balanceHiddenProvider);
    final today = todayOnPhone(ref.watch(clockProvider));
    final CashFlowReport(:totals, :interval, :missingCurrencies) = report;
    final buckets = _begun(report.buckets, today);
    final isOver = report.days.to.compareTo(today) < 0;
    // While amounts are hidden nothing tells that they are below zero.
    final isBelow = totals.end.isNegative && !hidden;
    final sentence = strings.t('reports.flow.${isOver ? 'had' : 'have'}${isBelow ? '_below' : ''}', {
      'amount': amountInWords(ref, totals.end, sign: isBelow ? MoneySign.none : MoneySign.auto),
    });
    final hasBalances = [
      totals.start,
      totals.end,
      for (final bucket in buckets) bucket.figures.end,
    ].any((balance) => balance.amount != 0);
    ColumnMark mark(String label, Money balance) =>
        (label: label, above: balance.isNegative ? 0 : balance.amount, below: balance.isNegative ? -balance.amount : 0);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Lead(
          sentence,
          more: strings.t('reports.flow.more', {
            'income': amountInWords(ref, totals.income),
            'expense': amountInWords(ref, totals.expense),
            'period': periodInWords(strings, query.period),
          }),
        ),
        if (missingCurrencies.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: StatusText(
              strings.t('reports.flow.missing', {
                'currencies': missingCurrencies
                    .map((code) => currencyName(strings, code))
                    .join(strings.t('common.list_separator')),
              }),
              key: const Key('flow-missing'),
            ),
          ),
        if (report.isConverted)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: Text(
              strings.t('reports.flow.converted', {
                'currency': strings.maybe('currency.${totals.end.currency}') ?? totals.end.currency,
              }),
              key: const Key('flow-converted'),
              style: AppText.caption,
            ),
          ),
        const SectionGap(),
        // A column below the line would say that they are below zero.
        if (hasBalances && !hidden) ...[
          AppCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.md,
              children: [
                Text(strings.t('reports.picture.balance_title'), style: AppText.caption),
                ColumnsPicture(
                  key: const Key('flow-picture'),
                  description: strings.t('reports.picture.balance'),
                  marks: [
                    // Where it started: one month alone would say nothing.
                    mark(strings.t('reports.picture.start'), totals.start),
                    for (final bucket in buckets)
                      mark(
                        bucketMark(strings, interval, bucket.days, withYear: buckets.length > 12),
                        bucket.figures.end,
                      ),
                  ],
                ),
              ],
            ),
          ),
          const SectionGap(),
        ],
        AppCard(
          key: const Key('flow-totals'),
          child: _Statement(
            flow: totals,
            days: report.days,
            query: query,
            isOver: isOver,
            hasMissing: missingCurrencies.isNotEmpty,
          ),
        ),
        // With one account, everything else is another account; that is no secret.
        if (query.account == null && totals.hasMoves)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.md, start: AppSpacing.xs),
            child: Text(strings.t('reports.flow.moves_help'), key: const Key('flow-moves'), style: AppText.caption),
          ),
        if (buckets.length > 1) ...[
          const SectionGap(),
          _Buckets<CashFlow>(
            key: ValueKey(query),
            buckets: buckets,
            atOnce: 6,
            builder: (context, bucket) => Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                _BucketHead(interval: interval, days: bucket.days, isPartial: bucket.isPartial),
                _Statement(
                  flow: bucket.figures,
                  days: bucket.days,
                  query: query,
                  isOver: bucket.days.to.compareTo(today) < 0,
                  hasMissing: missingCurrencies.isNotEmpty,
                ),
              ],
            ),
          ),
        ],
      ],
    );
  }
}

/// From the start to the end, one line for each thing that happened. What did not happen has no line.
class _Statement extends ConsumerWidget {
  const _Statement({
    required this.flow,
    required this.days,
    required this.query,
    required this.isOver,
    required this.hasMissing,
  });

  final CashFlow flow;
  final Days days;
  final ReportQuery query;
  final bool isOver;

  /// Something is left out for lack of a rate. The difference is not the work of the rates then.
  final bool hasMissing;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    Money minus(Money money) => Money(-money.amount, money.currency);
    AmountLine line(String name, Money amount, {bool isTotal = false, String? hint, VoidCallback? onTap}) => AmountLine(
      key: Key('flow-$name'),
      label: context.t('reports.flow.$name'),
      hint: hint,
      amount: amount,
      sign: isTotal ? MoneySign.auto : MoneySign.signed,
      isTotal: isTotal,
      onTap: onTap,
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (flow.start.amount != 0) line('start', flow.start, isTotal: true),
        if (flow.opening.amount != 0) line('opening', flow.opening),
        line(
          'income',
          flow.income,
          onTap: entriesAction(context, ref, flow.income, query.entries(TransactionType.income, days)),
        ),
        line(
          'expense',
          minus(flow.expense),
          onTap: entriesAction(context, ref, flow.expense, query.entries(TransactionType.expense, days)),
        ),
        if (flow.loansIn.amount != 0) line('loans_in', flow.loansIn, hint: context.t('reports.flow.loans_in_hint')),
        if (flow.loansOut.amount != 0)
          line('loans_out', minus(flow.loansOut), hint: context.t('reports.flow.loans_out_hint')),
        // The list of transfers holds both directions, and those between two accounts of this report: no way there.
        if (flow.movedIn.amount != 0) line('moved_in', flow.movedIn),
        if (flow.movedOut.amount != 0) line('moved_out', minus(flow.movedOut)),
        if (flow.rateDifference.amount != 0) line(hasMissing ? 'rate_missing' : 'rate', flow.rateDifference),
        const Padding(
          padding: EdgeInsetsDirectional.symmetric(vertical: AppSpacing.xs),
          child: Divider(),
        ),
        line(isOver ? 'end_over' : 'end', flow.end, isTotal: true),
      ],
    );
  }
}
