import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../contacts/contacts_feature.dart' show ContactSummary, Due, DueDirection, DueKind, DueStatus;
import '../../people_ledger/people_ledger_feature.dart' show AccountName, accountNameOf;

/// How a cost is divided. Its [name] is the API's value.
enum SplitMethod { equal, exact, percent }

/// The category the own part counts in.
typedef SplitCategory = ({String id, String name, String? icon, String? color});

/// What one of the others owes of it.
class ShareDue {
  const ShareDue({
    required this.id,
    required this.status,
    required this.settled,
    required this.waiting,
    required this.remaining,
    required this.isOverdue,
  });

  factory ShareDue.fromJson(Json json) => ShareDue(
    id: asString(json['id']),
    status: DueStatus.values.asNameMap()[json['status']] ?? DueStatus.open,
    settled: Money.fromJson(asJson(json['settled'])),
    waiting: Money.fromJson(asJson(json['waiting'])),
    remaining: Money.fromJson(asJson(json['remaining'])),
    isOverdue: asBool(json['is_overdue']),
  );

  final String id;
  final DueStatus status;
  final Money settled;

  /// In payments that are drafts or wait for an approval.
  final Money waiting;
  final Money remaining;
  final bool isOverdue;

  bool get isSettled => status == DueStatus.settled;

  /// What is paid or waits: their part cannot be taken out any more.
  int get taken => settled.amount + waiting.amount;
}

/// One part of a shared cost (`Share`).
class Share {
  const Share({required this.contact, required this.amount, required this.percent, required this.due});

  factory Share.fromJson(Json json) => Share(
    contact: json['contact'] is Json ? ContactSummary.fromJson(asJson(json['contact'])) : null,
    amount: Money.fromJson(asJson(json['amount'])),
    percent: asStringOrNull(json['percent']),
    due: json['due'] is Json ? ShareDue.fromJson(asJson(json['due'])) : null,
  );

  /// Null for the own part.
  final ContactSummary? contact;
  final Money amount;

  /// `33.33`, when it is split by percent.
  final String? percent;
  final ShareDue? due;
}

/// A cost that was paid for several people (`SharedExpense` in packages/contracts/openapi/shared_expenses.yaml).
class SharedExpense {
  const SharedExpense({
    required this.id,
    required this.title,
    required this.method,
    required this.total,
    required this.ownPart,
    required this.othersPart,
    required this.stillOwed,
    required this.isSettled,
    required this.transactionId,
    required this.account,
    required this.day,
    required this.shares,
    this.group,
    this.category,
    this.dueOn,
    this.canUpdate = false,
    this.canDelete = false,
    this.canCancelExpense = false,
  });

  factory SharedExpense.fromJson(Json json) {
    final can = asJson(json['can']);
    final expense = asJson(json['transaction']);
    final category = asJson(json['category']);
    return SharedExpense(
      id: asString(json['id']),
      title: asString(json['title']),
      group: asStringOrNull(json['group_label']),
      method: SplitMethod.values.asNameMap()[json['split_method']] ?? SplitMethod.equal,
      category: category.isEmpty
          ? null
          : (
              id: asString(category['id']),
              name: asString(category['name']),
              icon: asStringOrNull(category['icon']),
              color: asStringOrNull(category['color']),
            ),
      dueOn: asStringOrNull(json['due_on']),
      total: Money.fromJson(asJson(json['total'])),
      ownPart: Money.fromJson(asJson(json['own_part'])),
      othersPart: Money.fromJson(asJson(json['others_part'])),
      stillOwed: Money.fromJson(asJson(json['still_owed'])),
      isSettled: json['status'] == 'settled',
      transactionId: asString(expense['id']),
      account: accountNameOf(expense['account']) ?? (id: '', name: ''),
      day: asString(expense['occurred_on']),
      shares: asJsonList(json['shares']).map(Share.fromJson).toList(),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
      canCancelExpense: asBool(can['cancel_transaction']),
    );
  }

  final String id;
  final String title;

  /// What it belongs to, such as a trip.
  final String? group;
  final SplitMethod method;
  final SplitCategory? category;

  /// `YYYY-MM-DD`.
  final String? dueOn;
  final Money total;

  /// What counts as spending.
  final Money ownPart;
  final Money othersPart;
  final Money stillOwed;

  /// Everybody paid their part back.
  final bool isSettled;

  /// The expense it was paid with.
  final String transactionId;
  final AccountName account;

  /// Of the expense, `YYYY-MM-DD`.
  final String day;
  final List<Share> shares;
  final bool canUpdate;
  final bool canDelete;

  /// The expense can be cancelled together with the split.
  final bool canCancelExpense;

  /// Something is paid of it, or waits.
  bool get hasPayments => shares.any((share) => (share.due?.taken ?? 0) > 0);

  /// What [share] comes to as money owed, for the screen that records a payment of it.
  Due? dueOf(Share share) => switch (share) {
    Share(:final contact?, :final due?) => Due(
      id: due.id,
      contact: contact,
      direction: DueDirection.receivable,
      kind: DueKind.sharedExpense,
      title: title,
      amount: share.amount,
      settled: due.settled,
      waiting: due.waiting,
      remaining: due.remaining,
      dueOn: dueOn,
      status: due.status,
      isOverdue: due.isOverdue,
      originType: 'shared_expense',
      originId: id,
      canSettle: true,
    ),
    _ => null,
  };
}

/// Which splits the list shows.
enum SplitShow {
  all,
  open,
  settled;

  bool matches(SharedExpense split) => this == all || split.isSettled == (this == settled);
}
