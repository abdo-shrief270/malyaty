import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../categories/categories_feature.dart' show CategoryKind;
import 'report_query.dart';

Money _money(Object? json) => Money.fromJson(asJson(json));

Days _days(Object? json) => (from: asString(asJson(json)['from']), to: asString(asJson(json)['to']));

ReportInterval _interval(Object? value) => ReportInterval.values.asNameMap()[value] ?? ReportInterval.month;

/// An answer of packages/contracts/openapi/reports.yaml. Every number is the API's: the app adds none.
sealed class Report {
  const Report({required this.days});

  factory Report.fromJson(ReportView view, Json json) => switch (view) {
    ReportView.category => CategoryReport.fromJson(json),
    ReportView.trend => TrendReport.fromJson(json),
    ReportView.cashFlow => CashFlowReport.fromJson(json),
  };

  /// The days it is about, in the timezone of the workspace.
  final Days days;
}

/// A category as a report shows it.
class ReportCategory {
  const ReportCategory({required this.id, required this.name, this.icon, this.color, this.isArchived = false});

  static ReportCategory? fromJson(Object? value) {
    final json = asJson(value);
    if (json.isEmpty) return null;
    return ReportCategory(
      id: asString(json['id']),
      name: asString(json['name']),
      icon: asStringOrNull(json['icon']),
      color: asStringOrNull(json['color']),
      isArchived: asBool(json['is_archived']),
    );
  }

  final String id;
  final String name;
  final String? icon;
  final String? color;
  final bool isArchived;
}

/// What was spent or received in one category.
class CategoryEntry {
  const CategoryEntry({
    required this.category,
    required this.amount,
    required this.share,
    this.own,
    this.children = const [],
  });

  factory CategoryEntry.fromJson(Json json) => CategoryEntry(
    category: ReportCategory.fromJson(json['category']),
    amount: _money(json['amount']),
    share: asInt(json['share']),
    own: json['own_amount'] is Json ? _money(json['own_amount']) : null,
    children: asJsonList(json['children']).map(CategoryEntry.fromJson).toList(),
  );

  /// Null for what has no category.
  final ReportCategory? category;

  /// With what is in [children].
  final Money amount;

  /// Of the total of the report, in hundredths of a percent.
  final int share;

  /// What was recorded in the category itself. Null where the API does not say.
  final Money? own;
  final List<CategoryEntry> children;
}

/// Income or expenses by category, the biggest first.
class CategoryReport extends Report {
  const CategoryReport({
    required super.days,
    required this.kind,
    required this.total,
    required this.previousDays,
    required this.previousTotal,
    required this.entries,
  });

  factory CategoryReport.fromJson(Json json) => CategoryReport(
    days: _days(json['period']),
    kind: json['type'] == 'income' ? CategoryKind.income : CategoryKind.expense,
    total: _money(json['total']),
    previousDays: _days(json['previous']),
    previousTotal: _money(asJson(json['previous'])['total']),
    entries: asJsonList(json['categories']).map(CategoryEntry.fromJson).toList(),
  );

  final CategoryKind kind;
  final Money total;

  /// What to compare with.
  final Days previousDays;
  final Money previousTotal;
  final List<CategoryEntry> entries;
}

/// What came in, what went out and the difference.
class InAndOut {
  const InAndOut({required this.income, required this.expense, required this.net});

  factory InAndOut.fromJson(Json json) =>
      InAndOut(income: _money(json['income']), expense: _money(json['expense']), net: _money(json['net']));

  final Money income;
  final Money expense;
  final Money net;

  bool get isEmpty => income.amount == 0 && expense.amount == 0;
}

/// A month or a week, or the part of one that is in the period.
class Bucket<T> {
  const Bucket({required this.days, required this.isPartial, required this.figures});

  factory Bucket.fromJson(Json json, T Function(Json json) parse) =>
      Bucket(days: _days(json), isPartial: asBool(json['is_partial']), figures: parse(json));

  final Days days;
  final bool isPartial;
  final T figures;
}

class TrendReport extends Report {
  const TrendReport({required super.days, required this.interval, required this.totals, required this.buckets});

  factory TrendReport.fromJson(Json json) => TrendReport(
    days: _days(json['period']),
    interval: _interval(json['interval']),
    totals: InAndOut.fromJson(asJson(json['totals'])),
    buckets: [for (final bucket in asJsonList(json['buckets'])) Bucket.fromJson(bucket, InAndOut.fromJson)],
  );

  final ReportInterval interval;
  final InAndOut totals;
  final List<Bucket<InAndOut>> buckets;
}

/// From what the accounts had to what they have. The parts between come to the difference.
class CashFlow {
  const CashFlow({
    required this.start,
    required this.opening,
    required this.income,
    required this.expense,
    required this.loansIn,
    required this.loansOut,
    required this.movedIn,
    required this.movedOut,
    required this.rateDifference,
    required this.end,
  });

  factory CashFlow.fromJson(Json json) => CashFlow(
    start: _money(json['start_balance']),
    opening: _money(json['opening_balances']),
    income: _money(json['income']),
    expense: _money(json['expense']),
    loansIn: _money(json['loans_in']),
    loansOut: _money(json['loans_out']),
    movedIn: _money(json['moved_in']),
    movedOut: _money(json['moved_out']),
    rateDifference: _money(json['rate_difference']),
    end: _money(json['end_balance']),
  );

  final Money start;
  final Money opening;
  final Money income;
  final Money expense;

  /// Borrowed, or paid back: no income.
  final Money loansIn;

  /// Lent, paid back or paid for others: no spending.
  final Money loansOut;
  final Money movedIn;
  final Money movedOut;
  final Money rateDifference;
  final Money end;

  bool get hasMoves => movedIn.amount != 0 || movedOut.amount != 0;
}

class CashFlowReport extends Report {
  const CashFlowReport({
    required super.days,
    required this.interval,
    required this.isConverted,
    required this.missingCurrencies,
    required this.totals,
    required this.buckets,
  });

  factory CashFlowReport.fromJson(Json json) => CashFlowReport(
    days: _days(json['period']),
    interval: _interval(json['interval']),
    isConverted: asBool(json['is_converted']),
    missingCurrencies: asStringList(json['missing_currencies']),
    totals: CashFlow.fromJson(asJson(json['totals'])),
    buckets: [for (final bucket in asJsonList(json['buckets'])) Bucket.fromJson(bucket, CashFlow.fromJson)],
  );

  final ReportInterval interval;

  /// One of the accounts is in another currency than the workspace's.
  final bool isConverted;

  /// Of these something is not in the numbers, for lack of an exchange rate.
  final List<String> missingCurrencies;
  final CashFlow totals;
  final List<Bucket<CashFlow>> buckets;
}

// The widgets of the home screen ------------------------------------------------------------------------------------

/// This month until today, beside the same days of the month before (`MonthSummaryWidget`).
class MonthSummary {
  const MonthSummary({
    required this.days,
    required this.figures,
    required this.previousDays,
    required this.previousFigures,
  });

  factory MonthSummary.fromJson(Json json) => MonthSummary(
    days: _days(json['period']),
    figures: InAndOut.fromJson(json),
    previousDays: _days(asJson(json['previous'])['period']),
    previousFigures: InAndOut.fromJson(asJson(json['previous'])),
  );

  final Days days;
  final InAndOut figures;
  final Days previousDays;
  final InAndOut previousFigures;
}

/// All the categories after the biggest, together.
typedef RestOfCategories = ({int count, Money amount, int share});

/// The biggest expenses of this month (`TopCategoriesWidget`).
class TopCategories {
  const TopCategories({required this.days, required this.entries, this.rest});

  factory TopCategories.fromJson(Json json) {
    final rest = asJson(json['rest']);
    return TopCategories(
      days: _days(json['period']),
      entries: asJsonList(json['categories']).map(CategoryEntry.fromJson).toList(),
      rest: rest.isEmpty
          ? null
          : (count: asInt(rest['count']), amount: _money(rest['amount']), share: asInt(rest['share'])),
    );
  }

  final Days days;
  final List<CategoryEntry> entries;
  final RestOfCategories? rest;
}
