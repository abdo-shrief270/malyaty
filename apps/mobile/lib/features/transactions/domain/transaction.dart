import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../accounts/accounts_feature.dart' show AccountType;
import '../../attachments/attachments_feature.dart' show Attachment;
import '../../categories/categories_feature.dart' show CategoryKind, TagSummary, searchKey;
import '../../contacts/contacts_feature.dart' show ContactSummary;

/// What happened to the money. Its [name] is the API's value.
enum TransactionType {
  expense,
  income,
  transfer;

  static TransactionType parse(Object? value) => values.asNameMap()[value] ?? expense;

  /// The kind of category that fits. A transfer has none.
  CategoryKind? get categoryKind => switch (this) {
    expense => CategoryKind.expense,
    income => CategoryKind.income,
    transfer => null,
  };
}

/// Its [api] is the API's value. Only [recorded] ones are in a balance.
enum TransactionStatus {
  recorded('posted'),
  waiting('pending'),
  draft('draft'),
  cancelled('void');

  const TransactionStatus(this.api);

  final String api;

  /// One the app does not know is shown as waiting: it never passes for money that has moved.
  static TransactionStatus parse(Object? value) =>
      values.firstWhere((status) => status.api == value, orElse: () => waiting);
}

/// Something another module owns, as a transaction carries it.
typedef Named = ({String id, String name});

/// The account of a transaction, as its answer carries it.
typedef EntryAccount = ({String id, String name, AccountType type});

EntryAccount? _account(Object? json) {
  final account = asJson(json);
  return account.isEmpty
      ? null
      : (id: asString(account['id']), name: asString(account['name']), type: AccountType.of(account['type']));
}

Money? _moneyOrNull(Object? json) => json is Json ? Money.fromJson(json) : null;

/// The category of a part of the amount.
class EntryCategory {
  const EntryCategory({required this.id, required this.name, this.icon, this.color});

  static EntryCategory? fromJson(Object? value) {
    final json = asJson(value);
    if (json.isEmpty) return null;
    return EntryCategory(
      id: asString(json['id']),
      name: asString(json['name']),
      icon: asStringOrNull(json['icon']),
      color: asStringOrNull(json['color']),
    );
  }

  final String id;
  final String name;
  final String? icon;
  final String? color;
}

/// A part of the amount with its category. An undivided transaction has one.
class EntryLine {
  const EntryLine({
    required this.id,
    required this.amount,
    this.category,
    this.note,
    this.projectId,
    this.costCenterId,
  });

  factory EntryLine.fromJson(Json json) => EntryLine(
    id: asString(json['id']),
    amount: Money.fromJson(asJson(json['amount'])),
    category: EntryCategory.fromJson(json['category']),
    note: asStringOrNull(json['note']),
    projectId: asStringOrNull(json['project_id']),
    costCenterId: asStringOrNull(json['cost_center_id']),
  );

  final String id;
  final Money amount;
  final EntryCategory? category;
  final String? note;

  /// The project it is for. The answer has no name for it.
  final String? projectId;

  /// The car or other thing it is a cost of. The answer has no name for it either.
  final String? costCenterId;
}

/// The other side of a transfer. [account] and the rest are null when it is private to somebody else.
class OtherSide {
  const OtherSide({this.transactionId, this.account, this.amount});

  final String? transactionId;
  final EntryAccount? account;
  final Money? amount;

  bool get isHidden => account == null;
}

/// A rate as somebody typed it: one unit of [per] costs [rate] units of the other currency.
typedef TypedRate = ({String rate, String per});

/// Money that was spent, received or moved (`Transaction` in packages/contracts/openapi/transactions.yaml). A transfer is two of
/// them, one for each account.
class Transaction {
  const Transaction({
    required this.id,
    required this.type,
    required this.isIncoming,
    required this.status,
    required this.account,
    required this.amount,
    required this.day,
    this.rate,
    this.typedRate,
    this.worth,
    this.description,
    this.contact,
    this.lines = const [],
    this.tags = const [],
    this.attachments = const [],
    this.otherSide,
    this.isPrivate = false,
    this.createdBy,
    this.createdAt,
    this.voidedAt,
    this.voidReason,
    this.heldBy,
    this.holder,
    this.canUpdate = false,
    this.canPost = false,
    this.canSubmit = false,
    this.canVoid = false,
    this.canDelete = false,
  });

  factory Transaction.fromJson(Json json) {
    final can = asJson(json['can']);
    final contact = asJson(json['contact']);
    final other = asJson(json['counterpart']);
    final typed = asJson(json['fx_typed']);
    return Transaction(
      id: asString(json['id']),
      type: TransactionType.parse(json['type']),
      isIncoming: json['direction'] == 'in',
      status: TransactionStatus.parse(json['status']),
      account: _account(json['account']) ?? (id: '', name: '', type: AccountType.bank),
      amount: Money.fromJson(asJson(json['amount'])),
      day: asString(json['occurred_on']),
      rate: asStringOrNull(json['fx_rate']),
      typedRate: typed.isEmpty ? null : (rate: asString(typed['rate']), per: asString(typed['per'])),
      worth: _moneyOrNull(json['base_amount']),
      description: asStringOrNull(json['description']),
      contact: contact.isEmpty ? null : ContactSummary.fromJson(contact),
      lines: asJsonList(json['lines']).map(EntryLine.fromJson).toList(),
      tags: asJsonList(json['tags']).map(TagSummary.fromJson).toList(),
      // Read without the signed link that opens each file.
      attachments: Attachment.listOf(json['attachments']),
      otherSide: other.isEmpty
          ? null
          : OtherSide(
              transactionId: asStringOrNull(other['transaction_id']),
              account: asBool(other['is_hidden']) ? null : _account(other['account']),
              amount: _moneyOrNull(other['amount']),
            ),
      isPrivate: json['visibility'] == 'private',
      createdBy: asStringOrNull(asJson(json['created_by'])['name']),
      createdAt: asDateTime(json['created_at']),
      voidedAt: asDateTime(json['voided_at']),
      voidReason: asStringOrNull(json['void_reason']),
      heldBy: asStringOrNull(asJson(json['in_use_by'])['message']),
      holder: asStringOrNull(asJson(json['in_use_by'])['module']),
      canUpdate: asBool(can['update']),
      canPost: asBool(can['post']),
      canSubmit: asBool(can['submit']),
      canVoid: asBool(can['void']),
      canDelete: asBool(can['delete']),
    );
  }

  /// The part of a transaction that the list shows. Only this is kept on the phone: no files, because each comes with a
  /// link that opens it, no notes, no reasons, and nothing about who recorded it.
  static Json forPhone(Json json) => {
    for (final key in const [
      'id',
      'type',
      'direction',
      'status',
      'account',
      'amount',
      'occurred_on',
      'description',
      'contact',
      'counterpart',
      'visibility',
    ])
      key: json[key],
    'lines': [
      for (final line in asJsonList(json['lines']))
        {'id': line['id'], 'category': line['category'], 'amount': line['amount']},
    ],
  };

  final String id;
  final TransactionType type;

  /// Money that came into [account]: an income, or the second side of a transfer.
  final bool isIncoming;
  final TransactionStatus status;
  final EntryAccount account;

  /// Always above zero, in the currency of [account].
  final Money amount;

  /// `YYYY-MM-DD`
  final String day;

  /// What one unit of the account's currency was in the base currency, for showing.
  final String? rate;

  /// Null when the rate was looked up.
  final TypedRate? typedRate;

  /// The amount in the base currency. Null when that would tell what a hidden account got.
  final Money? worth;

  /// What it was for.
  final String? description;
  final ContactSummary? contact;
  final List<EntryLine> lines;
  final List<TagSummary> tags;
  final List<Attachment> attachments;

  /// Only of a transfer.
  final OtherSide? otherSide;

  /// Only its owner knows that it exists: that is always the signed-in user.
  final bool isPrivate;
  final String? createdBy;
  final DateTime? createdAt;
  final DateTime? voidedAt;
  final String? voidReason;

  /// The API's sentence about the record that needs this one as it is.
  final String? heldBy;

  /// The module of that record.
  final String? holder;
  final bool canUpdate;
  final bool canPost;
  final bool canSubmit;
  final bool canVoid;
  final bool canDelete;

  bool get isTransfer => type == TransactionType.transfer;
  bool get isCancelled => status == TransactionStatus.cancelled;
  bool get isSplit => lines.length > 1;

  /// The categories its parts have, each once.
  List<EntryCategory> get categories {
    final seen = <String>{};
    return [
      for (final line in lines)
        if (line.category case final category? when seen.add(category.id)) category,
    ];
  }

  /// The projects its parts are for, each once.
  Set<String> get projectIds => {for (final line in lines) ?line.projectId};

  /// The cars and other things its parts are a cost of, each once.
  Set<String> get costCenterIds => {for (final line in lines) ?line.costCenterId};

  /// Of a transfer, whichever side this is.
  EntryAccount? get from => isIncoming ? otherSide?.account : account;
  EntryAccount? get to => isIncoming ? account : otherSide?.account;
  Money? get sent => isIncoming ? otherSide?.amount : amount;
  Money? get received => isIncoming ? amount : otherSide?.amount;
}

/// What came in and went out of all that matches a list, in the base currency. The API adds it up.
class EntryTotals {
  const EntryTotals({required this.income, required this.expense, required this.net});

  factory EntryTotals.fromJson(Json json) => EntryTotals(
    income: Money.fromJson(asJson(json['income'])),
    expense: Money.fromJson(asJson(json['expense'])),
    net: Money.fromJson(asJson(json['net'])),
  );

  final Money income;
  final Money expense;
  final Money net;

  bool get isEmpty => income.amount == 0 && expense.amount == 0;
}

/// Amounts between [least] and [most], both in minor units of [currency] and both counted in.
typedef AmountRange = ({String currency, int? least, int? most});

/// Which transactions a list asks for. Null means any; without a [status] the cancelled ones are left out.
class TransactionQuery {
  const TransactionQuery({
    this.search = '',
    this.account,
    this.type,
    this.status,
    this.category,
    this.withoutCategory = false,
    this.tag,
    this.contact,
    this.project,
    this.costCenter,
    this.from,
    this.to,
    this.amount,
  });

  final String search;
  final Named? account;
  final TransactionType? type;
  final TransactionStatus? status;
  final Named? category;
  final bool withoutCategory;
  final Named? tag;
  final Named? contact;

  /// Transactions with a part for it.
  final Named? project;

  /// Transactions with a part that is a cost of it.
  final Named? costCenter;

  /// The first and the last day, `YYYY-MM-DD`.
  final String? from;
  final String? to;
  final AmountRange? amount;

  Object get _key =>
      (search, account, type, status, category, withoutCategory, tag, contact, project, costCenter, from, to, amount);

  @override
  bool operator ==(Object other) => other is TransactionQuery && other._key == _key;

  @override
  int get hashCode => _key.hashCode;

  /// Everything there is: what the screen opens with, and what the phone keeps.
  bool get isPlain => this == const TransactionQuery();

  /// Whether anything beside the search is chosen.
  bool get isFiltered => searching('') != const TransactionQuery();

  /// Whether it names something of one workspace, or holds what was typed there.
  bool get isOfOneWorkspace =>
      search.isNotEmpty ||
      account != null ||
      category != null ||
      tag != null ||
      contact != null ||
      project != null ||
      costCenter != null;

  TransactionQuery searching(String text) => TransactionQuery(
    search: text,
    account: account,
    type: type,
    status: status,
    category: category,
    withoutCategory: withoutCategory,
    tag: tag,
    contact: contact,
    project: project,
    costCenter: costCenter,
    from: from,
    to: to,
    amount: amount,
  );

  /// The query of `GET /transactions`.
  Map<String, String?> get parameters => {
    'filter[search]': search.isEmpty ? null : search,
    'filter[account_id]': account?.id,
    'filter[type]': type?.name,
    'filter[status]': status?.api,
    'filter[category_id]': category?.id,
    'filter[uncategorised]': withoutCategory ? 'true' : null,
    'filter[tag_id]': tag?.id,
    'filter[contact_id]': contact?.id,
    'filter[project_id]': project?.id,
    'filter[cost_center_id]': costCenter?.id,
    'filter[occurred_on][from]': from,
    'filter[occurred_on][to]': to,
    'filter[amount][currency]': amount?.currency,
    'filter[amount][from]': amount?.least?.toString(),
    'filter[amount][to]': amount?.most?.toString(),
  };

  /// Whether the list shows [entry], as far as the app can tell: the API decides when it is loaded again, for example
  /// about a category inside the one that was asked for.
  bool matches(Transaction entry) =>
      (status == null ? !entry.isCancelled : entry.status == status) &&
      (type == null || entry.type == type) &&
      (account == null || entry.account.id == account!.id) &&
      (contact == null || entry.contact?.id == contact!.id) &&
      (project == null || entry.projectIds.contains(project!.id)) &&
      (costCenter == null || entry.costCenterIds.contains(costCenter!.id)) &&
      (tag == null || entry.tags.any((other) => other.id == tag!.id)) &&
      (category == null || entry.lines.any((line) => line.category?.id == category!.id)) &&
      (!withoutCategory || (!entry.isTransfer && entry.lines.any((line) => line.category == null))) &&
      (from == null || entry.day.compareTo(from!) >= 0) &&
      (to == null || entry.day.compareTo(to!) <= 0) &&
      (amount == null || _isWithin(amount!, entry.amount)) &&
      [
        entry.description,
        for (final line in entry.lines) line.note,
      ].any((text) => searchKey(text ?? '').contains(searchKey(search)));

  static bool _isWithin(AmountRange range, Money amount) =>
      amount.currency == range.currency &&
      (range.least == null || amount.amount >= range.least!) &&
      (range.most == null || amount.amount <= range.most!);
}

/// The largest amount the API takes, in minor units.
const maxEntryAmount = 999999999999999;

/// The first and the last day the API takes.
const firstEntryDay = '1900-01-01';
const lastEntryDay = '2200-12-31';

const maxDescription = 500;
const maxLines = 50;
const maxTags = 20;

/// How many can be changed at once.
const maxAtOnce = 100;
