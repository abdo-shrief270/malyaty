import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../transactions/transactions_feature.dart' show Named;

/// Where a goal stands. Its [name] is the API's value.
enum GoalStatus { active, reached, archived }

/// Which goals a list shows.
enum GoalShow {
  current([GoalStatus.active, GoalStatus.reached]),
  archived([GoalStatus.archived]);

  const GoalShow(this.statuses);

  final List<GoalStatus> statuses;
}

Money? _moneyOrNull(Object? json) => json is Json ? Money.fromJson(json) : null;

Named? _named(Object? value) {
  final json = asJson(value);
  return json.isEmpty ? null : (id: asString(json['id']), name: asString(json['name']));
}

/// Something the workspace saves for (`Goal` in packages/contracts/openapi/goals.yaml). It only notes what was put aside:
/// it moves no money between accounts.
class Goal {
  const Goal({
    required this.id,
    required this.name,
    required this.status,
    required this.target,
    required this.saved,
    required this.missing,
    required this.percent,
    this.day,
    this.monthsLeft,
    this.monthly,
    this.account,
    this.canUpdate = false,
    this.canDelete = false,
    this.canContribute = false,
  });

  factory Goal.fromJson(Json json) {
    final can = asJson(json['can']);
    final day = asStringOrNull(json['target_on']);
    return Goal(
      id: asString(json['id']),
      name: asString(json['name']),
      status: GoalStatus.values.asNameMap()[json['status']] ?? GoalStatus.active,
      target: Money.fromJson(asJson(json['target'])),
      saved: Money.fromJson(asJson(json['saved'])),
      missing: Money.fromJson(asJson(json['missing'])),
      percent: asInt(json['percent']),
      day: day,
      monthsLeft: day == null ? null : asInt(json['months_left']),
      monthly: _moneyOrNull(json['suggested_monthly']),
      account: _named(json['account']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
      canContribute: asBool(can['contribute']),
    );
  }

  /// What the phone keeps of it for display: nothing can be done with an old answer.
  static Json forPhone(Json json) => {...json}..remove('can');

  final String id;
  final String name;
  final GoalStatus status;
  final Money target;

  /// What was put in and counts. Can be more than the target.
  final Money saved;
  final Money missing;

  /// Of the target, in whole percent. Can be above 100.
  final int percent;

  /// When it is needed, or null.
  final String? day;

  /// 0 when the day is in this month or has passed. Null without a day.
  final int? monthsLeft;

  /// What to put aside each month to get there. Null without a day.
  final Money? monthly;

  /// Where the money is kept. Null when none was chosen, and when it is hidden from the member: a form never sends the
  /// account unless somebody changed it.
  final Named? account;
  final bool canUpdate;
  final bool canDelete;
  final bool canContribute;

  String get currency => target.currency;
  bool get isReached => missing.amount <= 0;
  bool get isArchived => status == GoalStatus.archived;

  /// Whether money can still be put aside for it, and is needed.
  bool get takesMoney => canContribute && !isReached;

  /// Whether its day is before [today].
  bool hasPassed(String today) => day != null && day!.compareTo(today) < 0;
}

/// Money that was put aside for a goal (`GoalContribution`).
class GoalContribution {
  const GoalContribution({
    required this.id,
    required this.amount,
    required this.day,
    this.note,
    this.transactionId,
    this.counts = true,
    this.by,
    this.canDelete = false,
  });

  factory GoalContribution.fromJson(Json json) => GoalContribution(
    id: asString(json['id']),
    amount: Money.fromJson(asJson(json['amount'])),
    day: asString(json['contributed_on']),
    note: asStringOrNull(json['note']),
    transactionId: asStringOrNull(json['transaction_id']),
    counts: asBool(json['counts'], true),
    by: _named(json['created_by']),
    canDelete: asBool(asJson(json['can'])['delete']),
  );

  final String id;
  final Money amount;
  final String day;
  final String? note;

  /// Null when it names none, and when that is hidden from the member.
  final String? transactionId;

  /// False when the transaction it names was cancelled.
  final bool counts;
  final Named? by;
  final bool canDelete;
}
