import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../transactions/transactions_feature.dart' show Named, TransactionStatus;

/// How far an invoice is. Its [api] is the API's value.
enum InvoiceStatus {
  draft('draft'),
  sent('sent'),
  partial('partial'),
  paid('paid'),
  cancelled('void');

  const InvoiceStatus(this.api);

  final String api;

  static InvoiceStatus parse(Object? value) => values.where((status) => status.api == value).firstOrNull ?? draft;

  /// The client owes something for it.
  bool get isOwed => this == sent || this == partial;
}

/// The language an invoice is written in, whatever the app is in. Its [name] is the API's value.
enum InvoiceLanguage {
  ar,
  en;

  static InvoiceLanguage parse(Object? value) => value == 'en' ? en : ar;
}

Named? _named(Object? json) =>
    json is Json && asString(json['id']).isNotEmpty ? (id: asString(json['id']), name: asString(json['name'])) : null;

/// One line of an invoice (`InvoiceItem`).
class InvoiceItem {
  const InvoiceItem({
    required this.description,
    required this.quantity,
    required this.unitAmount,
    required this.amount,
    this.milestoneId,
    this.timeEntryIds = const [],
  });

  factory InvoiceItem.fromJson(Json json) => InvoiceItem(
    description: asString(json['description']),
    quantity: asString(json['quantity'], '1'),
    unitAmount: Money.fromJson(asJson(json['unit_amount'])),
    amount: Money.fromJson(asJson(json['amount'])),
    milestoneId: asStringOrNull(json['milestone_id']),
    timeEntryIds: asStringList(json['time_entry_ids']),
  );

  /// One or two lines.
  final String description;

  /// `1` or `2.50`.
  final String quantity;
  final Money unitAmount;
  final Money amount;
  final String? milestoneId;
  final List<String> timeEntryIds;
}

/// Who an invoice is from, as it is printed.
class InvoiceSender {
  const InvoiceSender({required this.name, this.tagline, this.address, this.paymentDetails});

  factory InvoiceSender.fromJson(Json json) => InvoiceSender(
    name: asString(json['name']),
    tagline: asStringOrNull(json['tagline']),
    address: asStringOrNull(json['address']),
    paymentDetails: asStringOrNull(json['payment_details']),
  );

  final String name;
  final String? tagline;
  final String? address;
  final String? paymentDetails;
}

/// Who an invoice is for, as it is printed.
class InvoiceClient {
  const InvoiceClient({required this.name, this.email, this.phone});

  factory InvoiceClient.fromJson(Json json) => InvoiceClient(
    name: asString(json['name']),
    email: asStringOrNull(json['email']),
    phone: asStringOrNull(json['phone']),
  );

  final String name;
  final String? email;
  final String? phone;
}

/// A payment of an invoice (`DuePayment` in contacts.yaml). It is taken off where the amount owed is.
class InvoicePayment {
  const InvoicePayment({
    required this.id,
    required this.amount,
    required this.day,
    required this.status,
    this.transactionId,
    this.createdById,
  });

  factory InvoicePayment.fromJson(Json json) => InvoicePayment(
    id: asString(json['id']),
    amount: Money.fromJson(asJson(json['amount'])),
    day: asString(json['occurred_on']),
    status: TransactionStatus.parse(json['status']),
    transactionId: asStringOrNull(json['transaction_id']),
    createdById: _named(json['created_by'])?.id,
  );

  final String id;

  /// In the currency of the invoice.
  final Money amount;

  /// `YYYY-MM-DD`.
  final String day;

  /// Of its transaction. Only a recorded one counts as paid.
  final TransactionStatus status;

  /// Null when it is in somebody's private account, or the role does not show transactions.
  final String? transactionId;
  final String? createdById;
}

/// An invoice as a list gives it (`Invoice` in packages/contracts/openapi/invoicing.yaml).
class Invoice {
  Invoice.fromJson(Json json)
    : id = asString(json['id']),
      number = asStringOrNull(json['number']),
      status = InvoiceStatus.parse(json['status']),
      isOverdue = asBool(json['is_overdue']),
      contact = _named(json['contact']) ?? (id: '', name: ''),
      project = _named(json['project']),
      currency = asString(json['currency']),
      subtotal = Money.fromJson(asJson(json['subtotal'])),
      discount = Money.fromJson(asJson(json['discount'])),
      total = Money.fromJson(asJson(json['total'])),
      paid = Money.fromJson(asJson(json['paid'])),
      waiting = Money.fromJson(asJson(json['waiting'])),
      remaining = Money.fromJson(asJson(json['remaining'])),
      issuedOn = asStringOrNull(json['issued_on']),
      dueOn = asStringOrNull(json['due_on']),
      language = InvoiceLanguage.parse(json['language']),
      lastSentAt = DateTime.tryParse(asString(json['last_sent_at'])),
      createdAt = DateTime.tryParse(asString(json['created_at'])),
      canUpdate = asBool(asJson(json['can'])['update']),
      canDelete = asBool(asJson(json['can'])['delete']),
      canIssue = asBool(asJson(json['can'])['issue']),
      canSend = asBool(asJson(json['can'])['send']),
      canPay = asBool(asJson(json['can'])['pay']),
      canCancel = asBool(asJson(json['can'])['void']);

  /// What a list shows of it. Only this is kept on the phone.
  static Json forPhone(Json json) => {
    for (final key in const [
      'id',
      'number',
      'status',
      'is_overdue',
      'contact',
      'project',
      'currency',
      'subtotal',
      'discount',
      'total',
      'paid',
      'waiting',
      'remaining',
      'issued_on',
      'due_on',
      'language',
      'last_sent_at',
      'created_at',
    ])
      key: json[key],
  };

  final String id;

  /// `INV-0012`. A draft has none until it is sent, unless somebody chose one.
  final String? number;
  final InvoiceStatus status;
  final bool isOverdue;
  final Named contact;
  final Named? project;

  /// ISO 4217, of every amount on it.
  final String currency;
  final Money subtotal;
  final Money discount;
  final Money total;

  /// What was paid of it so far.
  final Money paid;

  /// Payments that are recorded and do not count yet.
  final Money waiting;

  /// What is still owed: zero for a draft, and once it is paid or cancelled.
  final Money remaining;

  /// `YYYY-MM-DD`. Null on a draft whose days nobody chose.
  final String? issuedOn;
  final String? dueOn;
  final InvoiceLanguage language;

  /// When it was last emailed.
  final DateTime? lastSentAt;
  final DateTime? createdAt;
  final bool canUpdate;
  final bool canDelete;
  final bool canIssue;
  final bool canSend;
  final bool canPay;
  final bool canCancel;

  bool get isDraft => status == InvoiceStatus.draft;

  /// What can still be paid: what is owed, without the payments that wait.
  Money get left => Money(remaining.amount - waiting.amount, currency);

  /// Something of it is paid or on its way: it cannot be cancelled.
  bool get hasPayments => paid.amount > 0 || waiting.amount > 0;
}

/// An invoice with everything on it (`InvoiceWithItems`): the answers about one.
class FullInvoice extends Invoice {
  FullInvoice.fromJson(super.json)
    : notes = asStringOrNull(json['notes']),
      items = asJsonList(json['items']).map(InvoiceItem.fromJson).toList(),
      from = InvoiceSender.fromJson(asJson(json['from'])),
      to = InvoiceClient.fromJson(asJson(json['to'])),
      payments = asJsonList(json['payments']).map(InvoicePayment.fromJson).toList(),
      dueId = asStringOrNull(json['due_id']),
      issuedAt = DateTime.tryParse(asString(json['issued_at'])),
      lastSentTo = asStringOrNull(json['last_sent_to']),
      sentCount = asInt(json['sent_count']),
      createdBy = _named(json['created_by']),
      super.fromJson();

  final String? notes;
  final List<InvoiceItem> items;
  final InvoiceSender from;
  final InvoiceClient to;

  /// The last ones first.
  final List<InvoicePayment> payments;

  /// The amount owed it made. Null for a draft.
  final String? dueId;

  /// When it got its number.
  final DateTime? issuedAt;
  final String? lastSentTo;
  final int sentCount;
  final Named? createdBy;

  /// A draft whose stage keeps the member from sending it: only who may change the project may ask for a stage.
  bool get isHeldByStage => isDraft && canUpdate && !canSend && hasStage;

  bool get hasStage => items.any((item) => item.milestoneId != null);
}

/// What all invoices add up to in the base currency. The API adds.
class InvoiceTotals {
  const InvoiceTotals({
    required this.open,
    required this.overdue,
    required this.paidThisMonth,
    required this.isConverted,
    required this.unconverted,
  });

  factory InvoiceTotals.fromJson(Json json) => InvoiceTotals(
    open: Money.fromJson(asJson(json['open'])),
    overdue: Money.fromJson(asJson(json['overdue'])),
    paidThisMonth: Money.fromJson(asJson(json['paid_this_month'])),
    isConverted: asBool(json['is_converted']),
    unconverted: asStringList(json['unconverted_currencies']),
  );

  final Money open;

  /// The part of it whose day has passed.
  final Money overdue;
  final Money paidThisMonth;
  final bool isConverted;

  /// Currencies without a rate: their amounts are missing.
  final List<String> unconverted;
}

/// The chips over the list, and what each asks the API for.
enum InvoiceShow {
  all(null),
  waiting('unpaid'),
  late('overdue'),
  paid('paid'),
  drafts('draft');

  const InvoiceShow(this.filter);

  final String? filter;

  bool matches(Invoice invoice) => switch (this) {
    all => true,
    waiting => invoice.status.isOwed,
    late => invoice.status.isOwed && invoice.isOverdue,
    paid => invoice.status == InvoiceStatus.paid,
    drafts => invoice.isDraft,
  };
}

/// Which invoices a list asks for.
typedef InvoiceQuery = ({InvoiceShow show, String search, String? projectId});

/// The list the screen opens with. Its totals are those of all invoices.
const InvoiceQuery allInvoices = (show: InvoiceShow.all, search: '', projectId: null);

extension InvoiceQueryParts on InvoiceQuery {
  Map<String, String?> get parameters => {
    'filter[status]': show.filter,
    'filter[search]': search.isEmpty ? null : search,
    'filter[project_id]': projectId,
  };

  /// Whether the list shows [invoice].
  bool matches(Invoice invoice) =>
      show.matches(invoice) &&
      (projectId == null || invoice.project?.id == projectId) &&
      (search.isEmpty ||
          '${invoice.number ?? ''} ${invoice.contact.name}'.toLowerCase().contains(search.toLowerCase()));
}
