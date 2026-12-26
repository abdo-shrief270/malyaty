import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../attachments/attachments_feature.dart' show Attachment;
import 'contact.dart';

/// Who owes. Its [name] is the API's value.
enum DueDirection {
  /// The contact owes the workspace.
  receivable,

  /// The workspace owes the contact.
  payable,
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

/// Money owed between the workspace and one contact (`Due` in contracts/openapi/contacts.yaml).
class Due {
  const Due({
    required this.id,
    required this.contact,
    required this.direction,
    required this.title,
    required this.amount,
    required this.settled,
    required this.remaining,
    this.kind = DueKind.other,
    this.dueOn,
    this.status = DueStatus.open,
    this.isOverdue = false,
    this.originType,
    this.notes,
    this.attachments = const [],
    this.canUpdate = false,
    this.canCancel = false,
    this.canDelete = false,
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
      dueOn: asStringOrNull(json['due_on']),
      status: DueStatus.values.asNameMap()[json['status']] ?? DueStatus.open,
      isOverdue: asBool(json['is_overdue']),
      originType: json['origin'] is Json ? asString(asJson(json['origin'])['type']) : null,
      notes: asStringOrNull(json['notes']),
      // Read without the signed link that opens each file.
      attachments: Attachment.listOf(json['attachments']),
      canUpdate: asBool(can['update']),
      canCancel: asBool(can['cancel']),
      canDelete: asBool(can['delete']),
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

  /// `YYYY-MM-DD`, or null when no day was agreed.
  final String? dueOn;
  final DueStatus status;
  final bool isOverdue;

  /// The kind of record of another module that made it, or null. Such a due is changed there.
  final String? originType;
  final String? notes;
  final List<Attachment> attachments;
  final bool canUpdate;

  /// Whether it can be cancelled, or opened again.
  final bool canCancel;
  final bool canDelete;

  bool get hasOrigin => originType != null;
  bool get isOwed => status == DueStatus.open || status == DueStatus.partial;
  bool get isCancelled => status == DueStatus.cancelled;

  /// Something is paid: the contact, the direction and the currency are fixed.
  bool get hasPayments => settled.amount != 0;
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
