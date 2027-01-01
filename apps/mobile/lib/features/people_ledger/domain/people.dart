import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../contacts/contacts_feature.dart' show ContactSummary, Due, DueDirection, DueKind, DueTotals;
import '../../transactions/transactions_feature.dart' show TransactionStatus;

/// Which way the money went. Its [name] is the API's value.
enum LoanDirection {
  /// Somebody owes it to the workspace.
  lent(DueDirection.receivable),

  /// The workspace owes it.
  borrowed(DueDirection.payable);

  const LoanDirection(this.due);

  final DueDirection due;
}

/// The account a loan or a shared cost was recorded in.
typedef AccountName = ({String id, String name});

AccountName? accountNameOf(Object? json) =>
    json is Json ? (id: asString(json['id']), name: asString(json['name'])) : null;

/// The transaction a loan was recorded with. One in somebody's private account says only that there is one.
class LoanTransaction {
  const LoanTransaction({required this.isHidden, this.id, this.account, this.amount, this.day, this.status});

  factory LoanTransaction.fromJson(Json json) => LoanTransaction(
    isHidden: asBool(json['is_hidden']),
    id: asStringOrNull(json['transaction_id']),
    account: accountNameOf(json['account']),
    amount: json['amount'] is Json ? Money.fromJson(asJson(json['amount'])) : null,
    day: asStringOrNull(json['occurred_on']),
    status: json['status'] == null ? null : TransactionStatus.parse(json['status']),
  );

  final bool isHidden;
  final String? id;
  final AccountName? account;

  /// What moved. It stays when the amount of the loan is changed later.
  final Money? amount;

  /// `YYYY-MM-DD`.
  final String? day;
  final TransactionStatus? status;
}

/// Money lent or borrowed (`Loan` in packages/contracts/openapi/people_ledger.yaml). What is owed of it is its [due], and
/// both have the same id.
class Loan {
  const Loan({required this.id, required this.direction, required this.due, this.transaction, this.canCancel = false});

  factory Loan.fromJson(Json json) => Loan(
    id: asString(json['id']),
    direction: json['direction'] == 'borrowed' ? LoanDirection.borrowed : LoanDirection.lent,
    due: Due.fromJson(asJson(json['due'])),
    transaction: json['transaction'] is Json ? LoanTransaction.fromJson(asJson(json['transaction'])) : null,
    canCancel: asBool(asJson(json['can'])['cancel']),
  );

  final String id;
  final LoanDirection direction;
  final Due due;

  /// Null for an old loan that moved nothing here.
  final LoanTransaction? transaction;
  final bool canCancel;
}

/// One open due of a person, as the list names it.
class OpenDue {
  const OpenDue({
    required this.id,
    required this.kind,
    required this.title,
    required this.amount,
    required this.settled,
  });

  factory OpenDue.fromJson(Json json) => OpenDue(
    id: asString(json['id']),
    kind: DueKind.parse(json['kind']),
    title: asString(json['title']),
    amount: Money.fromJson(asJson(json['amount'])),
    settled: Money.fromJson(asJson(json['settled'])),
  );

  final String id;
  final DueKind kind;
  final String title;
  final Money amount;
  final Money settled;
}

/// What is open of one currency: agreed, paid and left.
typedef OpenAmount = ({Money amount, Money settled, Money remaining});

/// What is open with one person in one direction (`PersonBalanceSide`).
class BalanceSide {
  const BalanceSide({
    required this.amounts,
    required this.dueOn,
    required this.isOverdue,
    required this.count,
    required this.dues,
    this.unconverted = const [],
  });

  factory BalanceSide.fromJson(Json json) => BalanceSide(
    amounts: [
      for (final one in asJsonList(json['amounts']))
        (
          amount: Money.fromJson(asJson(one['amount'])),
          settled: Money.fromJson(asJson(one['settled'])),
          remaining: Money.fromJson(asJson(one['remaining'])),
        ),
    ],
    dueOn: asStringOrNull(json['due_on']),
    isOverdue: asBool(json['is_overdue']),
    count: asInt(json['count']),
    dues: asJsonList(json['dues']).map(OpenDue.fromJson).toList(),
    unconverted: asStringList(json['unconverted_currencies']),
  );

  /// One for each currency. They are never added here.
  final List<OpenAmount> amounts;

  /// The first day something of it is due, `YYYY-MM-DD`.
  final String? dueOn;
  final bool isOverdue;

  /// How many dues it comes from. [dues] holds the first few.
  final int count;
  final List<OpenDue> dues;

  /// Currencies without a rate: no total has them.
  final List<String> unconverted;
}

/// Everything that is open with one person (`PersonBalance`).
class PersonBalance {
  const PersonBalance({required this.person, this.receivable, this.payable});

  factory PersonBalance.fromJson(Json json) => PersonBalance(
    person: ContactSummary.fromJson(asJson(json['contact'])),
    receivable: json['receivable'] is Json ? BalanceSide.fromJson(asJson(json['receivable'])) : null,
    payable: json['payable'] is Json ? BalanceSide.fromJson(asJson(json['payable'])) : null,
  );

  final ContactSummary person;
  final BalanceSide? receivable;
  final BalanceSide? payable;

  /// Whoever owes and is owed stands in both lists.
  List<PersonSide> get sides => [
    if (receivable case final side?) (person: person, direction: DueDirection.receivable, side: side),
    if (payable case final side?) (person: person, direction: DueDirection.payable, side: side),
  ];
}

/// One person in one of the two lists.
typedef PersonSide = ({ContactSummary person, DueDirection direction, BalanceSide side});

/// What everybody owes and is owed together, or null while nobody knows it. The API adds.
DueTotals? totalsOf(Json meta) => meta['totals'] is Json ? DueTotals.fromJson(asJson(meta['totals'])) : null;
