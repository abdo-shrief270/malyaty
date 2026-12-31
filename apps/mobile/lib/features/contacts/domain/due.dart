import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../attachments/attachments_feature.dart' show Attachment;
import '../../transactions/transactions_feature.dart' show TransactionStatus, TransactionType;
import 'contact.dart';

/// Who owes. Its [name] is the API's value.
enum DueDirection {
  /// The contact owes the workspace.
  receivable,

  /// The workspace owes the contact.
  payable;

  /// What a payment is recorded as: money that comes in, or that goes out.
  TransactionType get paidAs => this == receivable ? TransactionType.income : TransactionType.expense;
}

/// What made the due. Its [api] is the API's value. A kind the app does not know yet is [other].
enum DueKind {
  other('other'),
  loan('loan'),
  sharedExpense('shared_expense'),
  milestone('milestone'),
  invoice('invoice'),
  vendorBill('vendor_bill'),
  expenseClaim('expense_claim');

  const DueKind(this.api);

  final String api;

  static DueKind parse(Object? value) => values.where((kind) => kind.api == value).firstOrNull ?? other;
}

/// Its [name] is the API's value.
enum DueStatus { open, partial, settled, cancelled }

/// A transaction that pays a due (`DuePayment` in packages/contracts/openapi/contacts.yaml).
class DuePayment {
  const DuePayment({
    required this.id,
    required this.amount,
    required this.day,
    required this.status,
    this.isHidden = false,
    this.transactionId,
    this.canRemove = false,
  });

  factory DuePayment.fromJson(Json json) => DuePayment(
    id: asString(json['id']),
    amount: Money.fromJson(asJson(json['amount'])),
    day: asString(json['occurred_on']),
    status: TransactionStatus.parse(json['status']),
    isHidden: asBool(json['is_hidden']),
    transactionId: asStringOrNull(json['transaction_id']),
    canRemove: asBool(asJson(json['can'])['remove']),
  );

  final String id;

  /// What it pays, in the currency of the due as it was then.
  final Money amount;

  /// `YYYY-MM-DD`, the day of the transaction.
  final String day;

  /// Of the transaction. Only a recorded one counts as paid.
  final TransactionStatus status;

  /// The transaction is in somebody's private account, or the role does not show it.
  final bool isHidden;
  final String? transactionId;
  final bool canRemove;
}

/// Money owed between the workspace and one contact (`Due` in packages/contracts/openapi/contacts.yaml).
class Due {
  const Due({
    required this.id,
    required this.contact,
    required this.direction,
    required this.title,
    required this.amount,
    required this.settled,
    required this.remaining,
    this.waiting,
    this.payments = const [],
    this.kind = DueKind.other,
    this.dueOn,
    this.status = DueStatus.open,
    this.isOverdue = false,
    this.originType,
    this.originId,
    this.notes,
    this.attachments = const [],
    this.canUpdate = false,
    this.canCancel = false,
    this.canDelete = false,
    this.canSettle = false,
  });

  factory Due.fromJson(Json json) {
    final can = asJson(json['can']);
    return Due(
      id: asString(json['id']),
      contact: ContactSummary.fromJson(asJson(json['contact'])),
      direction: json['direction'] == 'payable' ? DueDirection.payable : DueDirection.receivable,
      kind: DueKind.parse(json['kind']),
      title: asString(json['title']),
      amount: Money.fromJson(asJson(json['amount'])),
      settled: Money.fromJson(asJson(json['settled'])),
      remaining: Money.fromJson(asJson(json['remaining'])),
      waiting: json['waiting'] is Json ? Money.fromJson(asJson(json['waiting'])) : null,
      payments: asJsonList(json['payments']).map(DuePayment.fromJson).toList(),
      dueOn: asStringOrNull(json['due_on']),
      status: DueStatus.values.asNameMap()[json['status']] ?? DueStatus.open,
      isOverdue: asBool(json['is_overdue']),
      originType: json['origin'] is Json ? asString(asJson(json['origin'])['type']) : null,
      originId: json['origin'] is Json ? asStringOrNull(asJson(json['origin'])['id']) : null,
      notes: asStringOrNull(json['notes']),
      // Read without the signed link that opens each file.
      attachments: Attachment.listOf(json['attachments']),
      canUpdate: asBool(can['update']),
      canCancel: asBool(can['cancel']),
      canDelete: asBool(can['delete']),
      canSettle: asBool(can['settle']),
    );
  }

  /// The part of a due that the list shows. Only this is kept on the phone: no notes, and no files, because each comes
  /// with a link that opens it.
  static Json forPhone(Json json) => {
    for (final key in const [
      'id',
      'contact',
      'direction',
      'kind',
      'title',
      'amount',
      'settled',
      'waiting',
      'remaining',
      'due_on',
      'status',
      'is_overdue',
    ])
      key: json[key],
  };

  final String id;
  final ContactSummary contact;
  final DueDirection direction;
  final DueKind kind;
  final String title;
  final Money amount;

  /// What was paid of it so far.
  final Money settled;

  /// What is still owed: zero when settled or cancelled.
  final Money remaining;

  /// Payments that are not recorded yet. They are still owed, and cannot be paid a second time. Null from a phone that
  /// kept the due before the API told it.
  final Money? waiting;

  /// The last ones first. Only the answer for one due has them.
  final List<DuePayment> payments;

  /// `YYYY-MM-DD`, or null when no day was agreed.
  final String? dueOn;
  final DueStatus status;
  final bool isOverdue;

  /// The kind of record of another module that made it, or null. Such a due is changed there.
  final String? originType;

  /// That record's id.
  final String? originId;
  final String? notes;
  final List<Attachment> attachments;
  final bool canUpdate;

  /// Whether it can be cancelled, or opened again.
  final bool canCancel;
  final bool canDelete;

  /// Whether a payment can be recorded or linked.
  final bool canSettle;

  bool get hasOrigin => originType != null;
  bool get isOwed => status == DueStatus.open || status == DueStatus.partial;
  bool get isCancelled => status == DueStatus.cancelled;

  /// What can still be paid: what is owed, without the payments that wait.
  Money get left => Money(remaining.amount - (waiting?.amount ?? 0), remaining.currency);

  /// What is paid and what waits: the whole amount cannot be less.
  Money get taken => Money(settled.amount + (waiting?.amount ?? 0), settled.currency);

  /// Something is paid or waits: the contact, the direction and the currency are fixed.
  bool get hasPayments => taken.amount != 0;
}

/// What stays owed of a due, and how much of it waits to be counted.
typedef StaysOwed = ({Money owed, Money waiting});

/// What stays owed of [due], or what will once [adding] is paid of it. Money that [waits], for a day to come or for an
/// approval, is owed until it is recorded.
StaysOwed staysOwed(Due due, {Money? adding, bool waits = false}) {
  final more = adding?.amount ?? 0;
  final currency = due.remaining.currency;
  return (
    owed: Money(due.remaining.amount - (waits ? 0 : more), currency),
    waiting: Money((due.waiting?.amount ?? 0) + (waits ? more : 0), currency),
  );
}

/// What a list of dues adds up to in the base currency. The API adds, over every page.
class DueTotals {
  const DueTotals({
    required this.amount,
    required this.remaining,
    required this.isConverted,
    required this.unconverted,
  });

  factory DueTotals.fromJson(Json json) {
    Map<DueDirection, Money> each(String key) => {
      for (final direction in DueDirection.values) direction: Money.fromJson(asJson(asJson(json[direction.name])[key])),
    };
    return DueTotals(
      amount: each('amount'),
      remaining: each('remaining'),
      isConverted: asBool(json['is_converted']),
      unconverted: asStringList(json['unconverted_currencies']),
    );
  }

  /// The dues as they were agreed.
  final Map<DueDirection, Money> amount;
  final Map<DueDirection, Money> remaining;
  final bool isConverted;

  /// Currencies without a rate: their amounts are missing.
  final List<String> unconverted;
}

/// What is still owed in one direction, as the home page shows it (`DashboardOpenDues` in packages/contracts/openapi/dashboard.yaml).
class OpenDues {
  const OpenDues({
    required this.remaining,
    required this.late,
    required this.lateCount,
    required this.isConverted,
    required this.unconverted,
  });

  factory OpenDues.fromJson(Json json) => OpenDues(
    remaining: Money.fromJson(asJson(json['remaining'])),
    late: Money.fromJson(asJson(json['late'])),
    lateCount: asInt(json['late_count']),
    isConverted: asBool(json['is_converted']),
    unconverted: asStringList(json['unconverted_currencies']),
  );

  /// In the base currency.
  final Money remaining;

  /// The part of it whose day has passed.
  final Money late;

  /// How many are late, also in a currency without a rate.
  final int lateCount;
  final bool isConverted;

  /// Currencies without a rate: they are in neither amount.
  final List<String> unconverted;

  /// False when there is something, and nothing of it could be converted.
  bool get hasTotal => unconverted.isEmpty || remaining.amount != 0;
}

/// Which dues a list shows, by what became of them.
enum DueState {
  owed([DueStatus.open, DueStatus.partial]),
  overdue([DueStatus.open, DueStatus.partial]),
  settled([DueStatus.settled]),
  cancelled([DueStatus.cancelled]),
  all(DueStatus.values);

  const DueState(this.statuses);

  final List<DueStatus> statuses;
}

/// Which dues a list asks for. Null means any.
typedef DueQuery = ({
  String? contactId,
  DueDirection? direction,
  DueState state,
  DueKind? kind,
  String? from,
  String? to,
});

/// The dues a screen opens with.
const DueQuery owedDues = (contactId: null, direction: null, state: DueState.owed, kind: null, from: null, to: null);

extension DueQueryParts on DueQuery {
  /// The query of `GET /dues`. What is owed comes by its day, so the overdue ones are first; what is over comes newest
  /// first.
  Map<String, String?> get parameters => {
    'sort': state == DueState.settled || state == DueState.cancelled ? '-created_at' : 'due_on',
    'filter[contact_id]': contactId,
    'filter[direction]': direction?.name,
    'filter[kind]': kind?.api,
    if (state == DueState.overdue)
      'filter[overdue]': 'true'
    else if (state != DueState.all)
      'filter[status]': state.statuses.map((status) => status.name).join(','),
    'filter[due_on][from]': from,
    'filter[due_on][to]': to,
  };

  /// Whether the list shows [due].
  bool matches(Due due) {
    final day = due.dueOn;
    return (contactId == null || due.contact.id == contactId) &&
        (direction == null || due.direction == direction) &&
        (kind == null || due.kind == kind) &&
        state.statuses.contains(due.status) &&
        (state != DueState.overdue || due.isOverdue) &&
        (from == null || (day != null && day.compareTo(from!) >= 0)) &&
        (to == null || (day != null && day.compareTo(to!) <= 0));
  }
}
