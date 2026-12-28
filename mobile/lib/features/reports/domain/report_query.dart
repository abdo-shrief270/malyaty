import '../../categories/categories_feature.dart' show CategoryKind;
import '../../currency/currency_feature.dart' show isoDay;
import '../../transactions/transactions_feature.dart' show Named, TransactionQuery, TransactionStatus, TransactionType;

/// The three reports of the page.
enum ReportView { category, trend, cashFlow }

/// What a period is cut into. Its [name] is the API's value.
enum ReportInterval { month, week }

enum PeriodChoice { thisMonth, lastMonth, thisYear, lastTwelveMonths, own }

/// The first and the last day of something, both counted in, `YYYY-MM-DD`.
typedef Days = ({String from, String to});

/// The first and the last day the API takes, and the longest period.
const firstReportDay = '1900-01-01';
const lastReportDay = '2200-12-31';
const maxReportYears = 5;

DateTime _date(String day) {
  final date = DateTime.parse(day);
  return DateTime.utc(date.year, date.month, date.day);
}

/// The last day a period can have that starts on [from].
String lastDayFrom(String from) {
  final start = _date(from);
  final year = start.year + maxReportYears;
  // A leap day has no match five years later: the month ends a day earlier there.
  final monthEnd = DateTime.utc(year, start.month + 1, 0).day;
  final end = isoDay(DateTime.utc(year, start.month, (start.day < monthEnd ? start.day : monthEnd) - 1));
  return end.compareTo(lastReportDay) > 0 ? lastReportDay : end;
}

/// The days a report is about.
class ReportPeriod {
  const ReportPeriod.own(this.from, this.to) : choice = PeriodChoice.own;

  const ReportPeriod._(this.choice, this.from, this.to);

  /// The days of [choice] on the day [today]. A year and the last twelve months go to the end of the month or the year:
  /// the API compares such a period with the same days before it, until today.
  factory ReportPeriod.of(PeriodChoice choice, String today) {
    final now = _date(today);
    String day(int year, int month, int day) => isoDay(DateTime.utc(year, month, day));
    final (from, to) = switch (choice) {
      PeriodChoice.thisMonth || PeriodChoice.own => (day(now.year, now.month, 1), day(now.year, now.month + 1, 0)),
      PeriodChoice.lastMonth => (day(now.year, now.month - 1, 1), day(now.year, now.month, 0)),
      PeriodChoice.thisYear => (day(now.year, 1, 1), day(now.year, 12, 31)),
      PeriodChoice.lastTwelveMonths => (day(now.year, now.month - 11, 1), day(now.year, now.month + 1, 0)),
    };
    return ReportPeriod._(choice, from, to);
  }

  final PeriodChoice choice;
  final String from;
  final String to;

  Object get _key => (choice, from, to);

  @override
  bool operator ==(Object other) => other is ReportPeriod && other._key == _key;

  @override
  int get hashCode => _key.hashCode;
}

/// What a report asks the API for. What its [view] does not take is not sent.
class ReportQuery {
  const ReportQuery({
    required this.view,
    required this.period,
    this.kind = CategoryKind.expense,
    this.interval = ReportInterval.month,
    this.account,
    this.contact,
    this.tag,
    this.category,
    this.isOpening = false,
  });

  final ReportView view;
  final ReportPeriod period;

  /// Spent or received: what the report by category is about, and what [category] is of in the trend.
  final CategoryKind kind;
  final ReportInterval interval;
  final Named? account;
  final Named? contact;
  final Named? tag;

  /// Its children count with it.
  final Named? category;

  /// What the page opens with: the one that the phone keeps.
  final bool isOpening;

  bool get _isCashFlow => view == ReportView.cashFlow;

  Object get _key => (view, period, kind, interval, account, contact, tag, category, isOpening);

  @override
  bool operator ==(Object other) => other is ReportQuery && other._key == _key;

  @override
  int get hashCode => _key.hashCode;

  /// Whether it names something of one workspace.
  bool get isOfOneWorkspace => account != null || contact != null || tag != null || category != null;

  String get path => switch (view) {
    ReportView.category => '/reports/by-category',
    ReportView.trend => '/reports/trend',
    ReportView.cashFlow => '/reports/cash-flow',
  };

  Map<String, String?> get parameters => {
    // Which month it is, the workspace's timezone decides: the API knows it.
    if (period.choice != PeriodChoice.thisMonth) ...{'from': period.from, 'to': period.to},
    if (view == ReportView.category) 'type': kind.name else 'interval': interval.name,
    'filter[account_id]': account?.id,
    if (!_isCashFlow) ...{
      'filter[contact_id]': contact?.id,
      'filter[tag_id]': tag?.id,
      'filter[category_id]': category?.id,
    },
  };

  /// The list of the transactions behind a number of this report: those of [type] in [days], only what is recorded, with
  /// the same filters. [row] is a category of the report, [inside] one of the categories in it, and [withoutCategory] its
  /// entry without one. With a filter on a category, the row of its parent holds only what fits the filter: it leads to
  /// that, not to all of the parent.
  TransactionQuery entries(
    TransactionType type,
    Days days, {
    Named? row,
    Named? inside,
    bool withoutCategory = false,
  }) => TransactionQuery(
    type: type,
    status: TransactionStatus.recorded,
    from: days.from,
    to: days.to,
    account: account,
    contact: _isCashFlow ? null : contact,
    tag: _isCashFlow ? null : tag,
    category: _isCashFlow ? null : inside ?? category ?? row,
    withoutCategory: withoutCategory,
  );
}
