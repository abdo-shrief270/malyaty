import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../categories/categories_feature.dart' show BudgetGroup, Category;
import '../../projects/projects_feature.dart' show moneyOrNull;

/// How a workspace plans its spending. [api] is the API's value.
enum BudgetMode {
  none('none'),

  /// A limit for each category.
  limits('category_limit'),

  /// The money that came in is shared out.
  envelopes('envelope'),

  /// Needs, wants and savings are parts of the income.
  parts('percentage');

  const BudgetMode(this.api);

  final String api;

  /// What somebody can choose.
  static const ways = [limits, envelopes, parts];

  static BudgetMode parse(Object? value) => values.firstWhere((mode) => mode.api == value, orElse: () => none);
}

/// How far a plan is used up.
enum Standing {
  fine,

  /// Something is left, and a threshold was passed.
  near,

  /// Exactly all of it.
  used,

  /// More was spent than there is.
  over;

  /// Whether it asks for attention.
  bool get isMarked => this == over || this == near;
}

Money _money(Object? json) => Money.fromJson(asJson(json));

List<int> _numbers(Object? json) => [
  for (final item in json is List ? json : const <Object?>[])
    if (item is int) item,
];

/// What was planned, what was spent of it and what is left.
class Usage {
  const Usage({
    required this.amount,
    required this.carried,
    required this.spent,
    required this.left,
    this.percent,
    this.passed = const [],
  });

  factory Usage.fromJson(Json json) => Usage(
    amount: _money(json['amount']),
    carried: _money(json['carried_over']),
    spent: _money(json['spent']),
    left: _money(json['left']),
    percent: json['percent'] == null ? null : asInt(json['percent']),
    passed: _numbers(json['thresholds_passed']),
  );

  static Usage? orNull(Object? json) => json is Json ? Usage.fromJson(json) : null;

  final Money amount;

  /// What came along from the month before. Below zero when too much was spent then.
  final Money carried;
  final Money spent;

  /// Below zero when more was spent than there is.
  final Money left;

  /// Above 100 too. Null when there was nothing to spend.
  final int? percent;

  /// The thresholds that were passed.
  final List<int> passed;

  /// What there is to spend: what was planned, with what came along.
  Money get toSpend => Money(amount.amount + carried.amount, amount.currency);

  /// How much of a bar is full, 0 to 100. Where there was nothing to spend, anything spent fills it.
  int get usedPart => percent?.clamp(0, 100) ?? (left.isNegative ? 100 : 0);

  Standing get standing {
    if (left.isNegative) return Standing.over;
    if (left.amount == 0) return percent == null ? Standing.fine : Standing.used;
    return passed.isEmpty ? Standing.fine : Standing.near;
  }
}

/// A category as a plan names it, which can be archived since.
class PlanCategory {
  const PlanCategory({
    required this.id,
    required this.name,
    this.icon,
    this.color,
    this.parentId,
    this.isArchived = false,
  });

  factory PlanCategory.fromJson(Json json) => PlanCategory(
    id: asString(json['id']),
    name: asString(json['name']),
    icon: asStringOrNull(json['icon']),
    color: asStringOrNull(json['color']),
    parentId: asStringOrNull(json['parent_id']),
    isArchived: asBool(json['is_archived']),
  );

  PlanCategory.of(Category category)
    : id = category.id,
      name = category.name,
      icon = category.icon,
      color = category.color,
      parentId = category.parentId,
      isArchived = category.isArchived;

  static PlanCategory? orNull(Object? json) => json is Json ? PlanCategory.fromJson(json) : null;

  final String id;
  final String name;
  final String? icon;
  final String? color;
  final String? parentId;
  final bool isArchived;
}

/// For how long a limit holds. Its [name] is the API's value.
enum BudgetPeriod { monthly, total }

/// A spending limit (`Budget` in packages/contracts/openapi/budgets.yaml).
class Budget {
  const Budget({
    required this.id,
    required this.scope,
    required this.scopeId,
    required this.period,
    required this.amount,
    required this.startsOn,
    this.category,
    this.rollover = false,
    this.thresholds = const [],
    this.endsOn,
    this.canUpdate = false,
    this.canDelete = false,
  });

  factory Budget.fromJson(Json json) {
    final can = asJson(json['can']);
    return Budget(
      id: asString(json['id']),
      scope: asString(json['scope_type']),
      scopeId: asString(json['scope_id']),
      category: PlanCategory.orNull(json['category']),
      period: BudgetPeriod.values.asNameMap()[json['period']] ?? BudgetPeriod.monthly,
      amount: _money(json['amount']),
      rollover: asBool(json['rollover']),
      thresholds: _numbers(json['alert_thresholds']),
      startsOn: asString(json['starts_on']),
      endsOn: asStringOrNull(json['ends_on']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
    );
  }

  final String id;

  /// `category`, `project` or `cost_center`.
  final String scope;
  final String scopeId;
  final PlanCategory? category;
  final BudgetPeriod period;
  final Money amount;

  /// What is left comes along to the next month.
  final bool rollover;

  /// In percent: where somebody is told.
  final List<int> thresholds;

  /// `YYYY-MM-DD`
  final String startsOn;
  final String? endsOn;
  final bool canUpdate;
  final bool canDelete;

  bool get isTotal => period == BudgetPeriod.total;
}

/// What a limit beside the plan can be for. [words] is where its sentences are, and [key] what its widgets begin with.
enum LimitScope {
  project('project', words: 'projects', key: 'project-limit'),
  costCenter('cost_center', words: 'cost_centers', key: 'cost-center-limit');

  const LimitScope(this.api, {required this.words, required this.key});

  final String api;
  final String words;
  final String key;
}

/// A limit with what became of it in a month.
typedef BudgetMonth = ({Budget budget, Usage usage});

/// What a category cost. Without one, what has no category.
typedef Spent = ({PlanCategory? category, Money amount});

List<Spent> _spent(Object? json) => [
  for (final item in asJsonList(json)) (category: PlanCategory.orNull(item['category']), amount: _money(item['spent'])),
];

/// One of the three parts of the income in a month.
class GroupMonth {
  const GroupMonth({
    required this.group,
    required this.target,
    required this.usage,
    required this.categories,
    this.setAside,
  });

  final BudgetGroup group;

  /// In percent of the income.
  final int target;
  final Usage usage;
  final List<Spent> categories;

  /// What was put aside for goals. Only savings have it, and only for who may see goals.
  final Money? setAside;
}

/// The three parts of the income in a month.
class PartsMonth {
  const PartsMonth({
    required this.hasIncome,
    required this.groups,
    required this.withoutGroup,
    required this.withoutSpent,
    required this.unconverted,
  });

  factory PartsMonth.fromJson(Json json) {
    final without = asJson(json['without_group']);
    return PartsMonth(
      hasIncome: asBool(json['has_income']),
      groups: [
        for (final item in asJsonList(json['groups']))
          if (BudgetGroup.values.asNameMap()[item['group']] case final group?)
            GroupMonth(
              group: group,
              target: asInt(item['target_percent']),
              usage: Usage.fromJson(item),
              categories: _spent(item['categories']),
              setAside: moneyOrNull(item['set_aside']),
            ),
      ],
      withoutGroup: _spent(without['categories']),
      withoutSpent: _money(without['spent']),
      unconverted: asStringList(json['unconverted_currencies']),
    );
  }

  final bool hasIncome;
  final List<GroupMonth> groups;

  /// What was spent in categories that are neither needs nor wants.
  final List<Spent> withoutGroup;
  final Money withoutSpent;

  /// Money put aside in these has no rate, and is in no number.
  final List<String> unconverted;
}

/// An envelope in a month.
typedef Envelope = ({PlanCategory category, Usage usage, bool rollover});

/// A month in envelopes (`EnvelopeMonth`).
class EnvelopeMonth {
  const EnvelopeMonth({
    required this.month,
    required this.income,
    required this.fromBefore,
    required this.allotted,
    required this.toAllot,
    required this.envelopes,
    required this.withoutSpent,
    required this.without,
  });

  factory EnvelopeMonth.fromJson(Json json) {
    final without = asJson(json['without_envelope']);
    return EnvelopeMonth(
      month: asString(json['month']),
      income: _money(json['income']),
      fromBefore: _money(json['from_before']),
      allotted: _money(json['allotted']),
      toAllot: _money(json['to_allot']),
      envelopes: [
        for (final item in asJsonList(json['envelopes']))
          (
            category: PlanCategory.fromJson(asJson(item['category'])),
            usage: Usage.fromJson(item),
            rollover: asBool(item['rollover']),
          ),
      ],
      withoutSpent: _money(without['spent']),
      without: _spent(without['categories']),
    );
  }

  final String month;
  final Money income;

  /// What came along from the months before, or was taken off for them.
  final Money fromBefore;
  final Money allotted;

  /// What is still to share out. Below zero when more was shared out than there is.
  final Money toAllot;
  final List<Envelope> envelopes;
  final Money withoutSpent;
  final List<Spent> without;
}

/// The plan of a month, in the way that held then (`BudgetStatus`, with the envelopes where those were the way).
class MonthPlan {
  const MonthPlan({
    required this.month,
    required this.mode,
    required this.income,
    required this.expense,
    required this.budgets,
    this.daysLeft,
    this.total,
    this.perDay,
    this.parts,
    this.envelopes,
  });

  factory MonthPlan.fromJson(Json status, {Json? envelopes}) => MonthPlan(
    month: asString(status['month']),
    mode: BudgetMode.parse(status['mode']),
    income: _money(status['income']),
    expense: _money(status['expense']),
    daysLeft: status['days_left'] == null ? null : asInt(status['days_left']),
    total: Usage.orNull(status['total']),
    perDay: moneyOrNull(status['per_day']),
    budgets: [
      for (final item in asJsonList(status['budgets']))
        (budget: Budget.fromJson(asJson(item['budget'])), usage: Usage.fromJson(item)),
    ],
    parts: status['percentage'] is Json ? PartsMonth.fromJson(asJson(status['percentage'])) : null,
    envelopes: envelopes == null ? null : EnvelopeMonth.fromJson(envelopes),
  );

  /// `YYYY-MM`
  final String month;
  final BudgetMode mode;
  final Money income;
  final Money expense;

  /// Only in the month that runs.
  final int? daysLeft;
  final Usage? total;
  final Money? perDay;
  final List<BudgetMonth> budgets;
  final PartsMonth? parts;
  final EnvelopeMonth? envelopes;

  List<BudgetMonth> get limits => [
    for (final item in budgets)
      if (item.budget.category != null) item,
  ];

  List<BudgetMonth> limitsFor(LimitScope scope) => [
    for (final item in budgets)
      if (item.budget.scope == scope.api) item,
  ];
}

/// What one of the rows of the home widget is about.
enum PlanRowType { category, group, project, costCenter }

/// A row of the home widget: a part of the plan that is close to its end.
class WidgetRow {
  const WidgetRow({required this.type, required this.id, required this.usage, this.category});

  final PlanRowType type;
  final String id;
  final PlanCategory? category;
  final Usage usage;

  /// Savings are the better, the more is there.
  bool get isSavings => type == PlanRowType.group && id == BudgetGroup.savings.name;
}

/// The data of the home widget `budgets`, for the month that runs.
class WidgetPlan {
  const WidgetPlan({required this.mode, required this.daysLeft, required this.rows, this.total, this.perDay});

  factory WidgetPlan.fromJson(Json json) => WidgetPlan(
    mode: BudgetMode.parse(json['mode']),
    daysLeft: asInt(json['days_left']),
    total: Usage.orNull(json['total']),
    perDay: moneyOrNull(json['per_day']),
    rows: [
      for (final item in asJsonList(json['rows']))
        if (const {
              'category': PlanRowType.category,
              'budget_group': PlanRowType.group,
              'project': PlanRowType.project,
              'cost_center': PlanRowType.costCenter,
            }[item['type']]
            case final type?)
          WidgetRow(
            type: type,
            id: asString(item['id']),
            category: PlanCategory.orNull(item['category']),
            usage: Usage.fromJson(item),
          ),
    ],
  );

  final BudgetMode mode;
  final int daysLeft;
  final Usage? total;
  final Money? perDay;
  final List<WidgetRow> rows;
}
