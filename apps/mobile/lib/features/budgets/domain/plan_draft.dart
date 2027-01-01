import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../../core/text/digits.dart';
import '../../categories/categories_feature.dart' show BudgetGroup, Category, CategoryKind, CategoryList;
import '../data/budgets_api.dart' show Targets;
import 'budget.dart';

/// Where a new limit tells somebody, in percent.
const defaultThresholds = [80, 100];

const _defaultTargets = {BudgetGroup.needs: '50', BudgetGroup.wants: '30', BudgetGroup.savings: '20'};

/// A category in a plan that somebody is typing.
class PlanRow {
  PlanRow({
    required this.category,
    this.amount,
    this.saved,
    this.rollover = false,
    this.thresholds = defaultThresholds,
  });

  PlanRow.limit(Budget budget)
    : category = budget.category!,
      amount = budget.amount.amount,
      saved = budget.amount.amount,
      rollover = budget.rollover,
      thresholds = budget.thresholds;

  PlanRow.envelope(Envelope envelope)
    : category = envelope.category,
      amount = envelope.usage.amount.amount,
      saved = envelope.usage.amount.amount,
      rollover = envelope.rollover,
      thresholds = defaultThresholds;

  PlanCategory category;

  /// In minor units. Null while nothing is typed, and for what is no amount.
  int? amount;

  /// What is typed is no amount.
  bool isUnreadable = false;

  /// What is planned already. Null for one that was added here.
  int? saved;
  bool rollover;
  List<int> thresholds;

  /// Counts the times [amount] came from the API while the field was there: its text has to be written anew.
  int round = 0;

  bool get isChanged => isUnreadable || amount != saved;
}

/// A newer answer of the API under what somebody is typing: a row they did not touch follows it, and one that is new
/// there comes in. Gives the ones that got an amount this way, such as limits of an earlier time that are back.
List<PlanRow> followPlan(List<PlanRow> rows, List<PlanRow> out, List<PlanRow> now) {
  final news = {for (final row in now) row.category.id: row};
  final back = <PlanRow>[];
  for (final row in [...rows, ...out]) {
    final saved = news.remove(row.category.id);
    if (!row.isChanged) {
      if (row.saved == null && saved != null) back.add(row);
      if (row.amount != saved?.amount) row.round++;
      row.amount = saved?.amount;
    }
    row.saved = saved?.saved;
    if (saved != null) {
      row
        ..rollover = saved.rollover
        ..thresholds = saved.thresholds
        ..category = saved.category;
    }
  }
  rows.addAll(news.values);
  return [...back, ...news.values];
}

/// What a switch says for all the rows that are saved. Null when they are not all the same.
bool? commonSwitch(Iterable<PlanRow> rows, bool Function(PlanRow row) isOn, {required bool fallback}) {
  final said = {
    for (final row in rows)
      if (row.saved != null) isOn(row),
  };
  return said.isEmpty ? fallback : said.singleOrNull;
}

/// [thresholds] after the two switches, where null leaves a switch alone. What else there was, set by another client,
/// stays.
List<int> thresholdsWith(List<int> thresholds, {required bool? near, required bool? used}) => [
  for (final percent in thresholds)
    if (!defaultThresholds.contains(percent)) percent,
  if (near ?? thresholds.contains(80)) 80,
  if (used ?? thresholds.contains(100)) 100,
]..sort();

bool sameThresholds(List<int> one, List<int> other) =>
    one.length == other.length && [for (final (at, percent) in one.indexed) percent == other[at]].every((same) => same);

/// The whole percent somebody typed, 0 to 100, in any digits. Null when it is none.
int? readWholePercent(String text) {
  final typed = westernDigits(text).replaceAll(RegExp(r'[%٪\s]'), '');
  final whole = RegExp(r'^0*(\d{1,3})(?:[.,٫]0*)?$').firstMatch(typed)?[1];
  final percent = whole == null ? null : int.parse(whole);
  return percent == null || percent > 100 ? null : percent;
}

/// So many percent of an amount, rounded down.
Money percentPart(Money money, int percent) =>
    Money((BigInt.from(money.amount) * BigInt.from(percent) ~/ BigInt.from(100)).toInt(), money.currency);

/// Why the amount of a row cannot be saved.
enum RowProblem { unreadable, missingOrZero, missingOrOut, zero, tooLarge }

/// The plan of this month while somebody changes it. Each way keeps what was typed for it when another one is looked at.
class PlanDraft {
  PlanDraft(MonthPlan plan, {required this.categories, this.lastMonth}) {
    heed(plan);
    way = plan.mode == BudgetMode.none ? BudgetMode.limits : plan.mode;
    final saved = [for (final item in plan.limits) PlanRow.limit(item.budget)];
    final shared = [...?plan.envelopes?.envelopes.map(PlanRow.envelope)];
    limits.addAll(saved.isEmpty ? _suggested() : saved);
    envelopes.addAll(shared.isEmpty ? _suggested() : shared);
    targets = _targetTexts();
    near = commonSwitch(saved, (row) => row.thresholds.contains(80), fallback: true);
    used = commonSwitch(saved, (row) => row.thresholds.contains(100), fallback: true);
    carry = commonSwitch(saved, (row) => row.rollover, fallback: false);
    stays = commonSwitch(shared, (row) => row.rollover, fallback: true);
    _untouched = _switches;
  }

  final CategoryList categories;

  /// What each category cost last month. Null when nobody knows.
  final Map<String, Money>? lastMonth;

  /// The way that is saved.
  BudgetMode mode = BudgetMode.none;
  late BudgetMode way;
  String month = '';
  Money income = const Money(0, '');

  /// What there is to share out this month, with what came along from before.
  int pot = 0;

  final limits = <PlanRow>[];

  /// Saved before, and taken out here.
  final limitsOut = <PlanRow>[];
  final envelopes = <PlanRow>[];
  final envelopesOut = <PlanRow>[];

  /// As it is typed.
  late Map<BudgetGroup, String> targets;
  Targets? savedTargets;

  /// The switches of the limits. Null where they are not all the same: then each stays as it is.
  bool? near;
  bool? used;
  bool? carry;

  /// What is left in an envelope stays for the next month.
  bool? stays;
  late final Object _untouched;

  /// The way is chosen, but what is in it is not saved yet.
  bool isHalf = false;

  /// The categories of the last call, in its order: a refusal names them by their place.
  List<String> sent = const [];

  Object get _switches => (near, used, carry, stays);
  String get currency => income.currency;
  bool get isLimits => way == BudgetMode.limits;
  bool get isParts => way == BudgetMode.parts;
  List<PlanRow> get rows => isLimits ? limits : envelopes;
  List<PlanRow> get out => isLimits ? limitsOut : envelopesOut;

  Map<BudgetGroup, String> _targetTexts() => {
    for (final group in BudgetGroup.values)
      group: switch (savedTargets) {
        null => _defaultTargets[group]!,
        final saved => '${_targetOf(saved, group)}',
      },
  };

  static int _targetOf(Targets targets, BudgetGroup group) => switch (group) {
    BudgetGroup.needs => targets.needs,
    BudgetGroup.wants => targets.wants,
    BudgetGroup.savings => targets.savings,
  };

  /// What somebody may want to start with: the main categories money went to last month, or else the first ones.
  List<PlanRow> _suggested() {
    final main = [
      for (final category in categories.group(CategoryKind.expense, null))
        if (!category.isArchived && category.isCounted) category,
    ];
    final spent = [
      for (final Category category in main)
        if (lastMonth?.containsKey(category.id) ?? false) category,
    ];
    return [
      for (final category in spent.isEmpty ? main.take(6) : spent) PlanRow(category: PlanCategory.of(category)),
    ];
  }

  /// Takes over what the API says about the month, but no row.
  void heed(MonthPlan plan) {
    mode = plan.mode;
    month = plan.month;
    income = plan.income;
    final shared = plan.envelopes;
    pot = shared == null ? plan.income.amount : shared.income.amount + shared.fromBefore.amount;
    if (plan.parts case final parts?) {
      final saved = {for (final group in parts.groups) group.group: group.target};
      savedTargets = (
        needs: saved[BudgetGroup.needs] ?? 0,
        wants: saved[BudgetGroup.wants] ?? 0,
        savings: saved[BudgetGroup.savings] ?? 0,
      );
    }
  }

  /// A newer answer under what is typed. Gives the limits that came in.
  List<PlanRow> follow(MonthPlan plan) {
    heed(plan);
    if (plan.envelopes case final now?) {
      followPlan(envelopes, envelopesOut, [for (final item in now.envelopes) PlanRow.envelope(item)]);
    }
    return plan.mode == BudgetMode.limits
        ? followPlan(limits, limitsOut, [for (final item in plan.limits) PlanRow.limit(item.budget)])
        : const [];
  }

  // --- The rows

  void takeOut(PlanRow row) {
    rows.remove(row);
    if (row.saved != null) out.add(row);
  }

  void bringBack(PlanRow row) {
    out.remove(row);
    rows.add(row);
  }

  /// Gives the row for [category], which may have been there.
  PlanRow add(PlanCategory category) {
    bool isIt(PlanRow row) => row.category.id == category.id;
    final there = rows.where(isIt).firstOrNull;
    if (there != null) return there;
    final removed = out.where(isIt).firstOrNull;
    if (removed != null) {
      bringBack(removed);
      return removed;
    }
    final row = PlanRow(category: category);
    rows.add(row);
    return row;
  }

  /// [largest] is the largest amount the API takes.
  RowProblem? problemOf(PlanRow row, {required int largest}) => switch (row.amount) {
    _ when row.isUnreadable => RowProblem.unreadable,
    null when row.saved == null => null,
    null => isLimits ? RowProblem.missingOrOut : RowProblem.missingOrZero,
    0 when isLimits => RowProblem.zero,
    final amount when amount > largest => RowProblem.tooLarge,
    _ => null,
  };

  /// Nothing at all was typed.
  bool get isEmpty => !isParts && out.isEmpty && rows.every((row) => row.amount == null && !row.isUnreadable);

  // --- What it comes to

  Map<BudgetGroup, int?> get percents => {for (final group in BudgetGroup.values) group: readWholePercent(targets[group]!)};

  int get percentSum => percents.values.fold(0, (sum, percent) => sum + (percent ?? 0));

  /// Null while they do not add up to 100.
  Targets? get wantedTargets => switch (percents) {
    {BudgetGroup.needs: final needs?, BudgetGroup.wants: final wants?, BudgetGroup.savings: final savings?}
        when percentSum == 100 =>
      (needs: needs, wants: wants, savings: savings),
    _ => null,
  };

  /// What is still to share out. Below zero when it is more than there is.
  Money get toShare => Money(pot - envelopes.fold(0, (sum, row) => sum + (row.amount ?? 0)), currency);

  /// What came along from the months before.
  Money get fromBefore => Money(pot - income.amount, currency);

  /// Something was typed that is not saved.
  bool get isDirty =>
      (mode != BudgetMode.none && way != mode) ||
      [...limits, ...envelopes].any((row) => row.isChanged) ||
      limitsOut.isNotEmpty ||
      envelopesOut.isNotEmpty ||
      BudgetGroup.values.any((group) => targets[group] != _targetTexts()[group]) ||
      _switches != _untouched;

  // --- What is sent

  /// Whether the way, and the parts of the income with it, are saved.
  bool get hasWay => mode == way && (!isParts || savedTargets == wantedTargets);

  /// All the limits there will be.
  List<Json> get limitInputs => [
    for (final row in limits)
      if (row.amount case final amount?)
        {
          'category_id': row.category.id,
          'amount': Money(amount, currency).toJson(),
          'rollover': carry ?? row.rollover,
          'alert_thresholds': thresholdsWith(row.thresholds, near: near, used: used),
        },
  ];

  /// The envelopes that change.
  List<Json> get envelopeInputs => [
    for (final row in envelopes)
      if (row.amount case final amount? when amount != row.saved || (stays ?? row.rollover) != row.rollover)
        {
          'category_id': row.category.id,
          'amount': Money(amount, currency).toJson(),
          'rollover': stays ?? row.rollover,
        },
    for (final row in envelopesOut)
      if (row.saved != null) {'category_id': row.category.id, 'amount': null},
  ];

  /// Whether the API has everything that is typed for the present way.
  bool get isSaved => isLimits
      ? limitsOut.every((row) => row.saved == null) &&
            limits.every(
              (row) =>
                  !row.isChanged &&
                  (row.saved == null ||
                      row.rollover == (carry ?? row.rollover) &&
                          sameThresholds(row.thresholds, thresholdsWith(row.thresholds, near: near, used: used))),
            )
      : envelopeInputs.isEmpty;
}
