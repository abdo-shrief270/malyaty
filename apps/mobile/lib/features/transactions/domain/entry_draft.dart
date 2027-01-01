import 'dart:convert';

import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../accounts/accounts_feature.dart' show Account, AccountType;
import '../../categories/categories_feature.dart' show CategoryKind, TagSummary;
import '../../contacts/contacts_feature.dart' show ContactSummary;
import 'template.dart';
import 'transaction.dart';

/// An account in the form. [isPrivate] is what the form says about who will see the transaction.
class DraftAccount {
  const DraftAccount({
    required this.id,
    required this.name,
    required this.type,
    required this.currency,
    this.isPrivate = false,
  });

  DraftAccount.of(Account account)
    : id = account.id,
      name = account.name,
      type = account.type,
      currency = account.currency,
      isPrivate = account.isPrivate;

  final String id;
  final String name;
  final AccountType type;
  final String currency;
  final bool isPrivate;
}

/// A part of the amount in the form.
class DraftPart {
  DraftPart({this.id, this.amount, this.note = '', this.hadNote = false});

  /// Null for a new part.
  final String? id;

  /// Null until there is one. An undivided amount has none of its own.
  Money? amount;
  String note;

  /// The part had a note when the form opened: an empty one takes it off.
  final bool hadNote;

  /// The project it is for, as far as somebody [saysProject]: until then the request says nothing about it.
  String? projectId;
  bool saysProject = false;

  void setProject(String? id) {
    projectId = id;
    saysProject = true;
  }

  /// The car or other thing it is a cost of, in the same way.
  String? costCenterId;
  bool saysCostCenter = false;

  void setCostCenter(String? id) {
    costCenterId = id;
    saysCostCenter = true;
  }

  /// Between "spent" and "received" the categories differ. Each keeps its own, so that switching back brings it back.
  final Map<CategoryKind, EntryCategory> categories = {};
}

/// What a form holds: a transaction that is being recorded or changed, or the content of a template. It turns into the
/// fields of the API, and tells what is different from another one.
class EntryDraft {
  EntryDraft({required this.type, List<DraftPart>? parts, this.tags = const []}) : parts = parts ?? [DraftPart()];

  factory EntryDraft.of(Transaction entry) {
    DraftAccount? account(EntryAccount? account, Money? amount) => account == null || amount == null
        ? null
        : DraftAccount(
            id: account.id,
            name: account.name,
            type: account.type,
            currency: amount.currency,
            isPrivate: entry.isPrivate && account.id == entry.account.id,
          );
    final kind = entry.type.categoryKind;
    final parts = [
      for (final line in entry.lines)
        DraftPart(
            id: line.id,
            amount: entry.isSplit ? line.amount : null,
            note: line.note ?? '',
            hadNote: line.note != null,
          )
          ..categories.addAll({if (kind != null && line.category != null) kind: line.category!})
          ..projectId = line.projectId
          ..saysProject = line.projectId != null
          ..costCenterId = line.costCenterId
          ..saysCostCenter = line.costCenterId != null,
    ];
    final isTransfer = entry.isTransfer;
    return EntryDraft(type: entry.type, parts: parts.isEmpty ? null : parts, tags: entry.tags)
      ..account = isTransfer ? account(entry.from, entry.sent) : account(entry.account, entry.amount)
      ..to = isTransfer ? account(entry.to, entry.received) : null
      ..amount = isTransfer ? entry.sent : entry.amount
      ..received = isTransfer ? entry.received : null
      ..day = entry.day
      ..description = entry.description ?? ''
      ..contact = entry.contact
      ..typedRate = entry.typedRate
      ..status = entry.status;
  }

  /// What [template] fills in. It names things by their id only: [account] finds an account, and what else has no name
  /// here gets an empty one, for the form to look up.
  factory EntryDraft.ofTemplate(Template template, DraftAccount? Function(String id) account) {
    final Template(:payload, :type) = template;
    final kind = type.categoryKind;
    DraftAccount? find(String? id) => id == null ? null : account(id);
    final contactId = asStringOrNull(payload['contact_id']);
    final lines = asJsonList(payload['lines']);
    return EntryDraft(
        type: type,
        parts: [
          if (lines.isEmpty) DraftPart(),
          for (final line in lines)
            DraftPart(
                amount: line['amount'] is Json ? Money.fromJson(asJson(line['amount'])) : null,
                note: asString(line['note']),
              )
              ..categories.addAll({
                if (kind != null && line['category_id'] is String)
                  kind: EntryCategory(id: asString(line['category_id']), name: ''),
              }),
        ],
        tags: [for (final id in asStringList(payload['tag_ids'])) TagSummary(id: id, name: '')],
      )
      ..account = find(template.accountId)
      ..to = find(template.toAccountId)
      ..amount = template.amount
      ..received = template.received
      ..description = asString(payload['description'])
      ..contact = contactId == null ? null : ContactSummary(id: contactId, name: '');
  }

  TransactionType type;

  /// Where the money comes from or goes to. Of a transfer the first one.
  DraftAccount? account;

  /// Only of a transfer.
  DraftAccount? to;
  Money? amount;

  /// What arrives, of a transfer between two currencies.
  Money? received;

  /// `YYYY-MM-DD`, or null for today.
  String? day;
  String description = '';
  ContactSummary? contact;
  List<TagSummary> tags;

  /// At least one. More than one is a split.
  List<DraftPart> parts;

  /// Null for the rate of the day.
  TypedRate? typedRate;
  TransactionStatus status = TransactionStatus.recorded;

  bool get isTransfer => type == TransactionType.transfer;
  bool get isSplit => !isTransfer && parts.length > 1;

  /// A transfer between two currencies: both amounts are asked for.
  bool get hasTwoAmounts => isTransfer && account != null && to != null && account!.currency != to!.currency;

  /// The currency that needs a rate to [base], or null when none does. Of a transfer only when neither account is in the
  /// base currency: otherwise the two amounts are the rate.
  String? foreignTo(String base) {
    final currency = account?.currency;
    if (currency == null || currency == base || (isTransfer && (to == null || to!.currency == base))) return null;
    return currency;
  }

  /// The currency of what the amounts say so far, also without an account.
  String? get amountCurrency => amount?.currency ?? parts.map((part) => part.amount?.currency).nonNulls.firstOrNull;

  EntryCategory? categoryOf(DraftPart part) => part.categories[type.categoryKind];

  /// What of the amount has no part yet, in minor units. Negative when the parts are more.
  int get left => (amount?.amount ?? 0) - parts.fold(0, (sum, part) => sum + (part.amount?.amount ?? 0));

  /// Everything the form says, as the API takes it. [base] is the base currency of the workspace.
  Json fields({required String base}) {
    final text = description.trim();
    final foreign = foreignTo(base);
    return {
      if (isTransfer) ...{
        'from_account_id': account?.id,
        'to_account_id': to?.id,
      } else ...{
        'type': type.name,
        'account_id': account?.id,
      },
      'amount': amount?.toJson(),
      if (hasTwoAmounts) 'received': received?.toJson(),
      'occurred_on': day,
      'description': text.isEmpty ? null : text,
      'contact_id': contact?.id,
      if (!isTransfer) 'lines': [for (final part in parts) _line(part)],
      'tag_ids': [for (final tag in tags) tag.id],
      if (foreign != null) 'fx_typed': typedRate == null ? null : {'rate': typedRate!.rate, 'per': typedRate!.per},
    };
  }

  Json _line(DraftPart part) {
    final note = part.note.trim();
    return {
      if (part.id != null) 'id': part.id,
      'category_id': categoryOf(part)?.id,
      if (isSplit) 'amount': part.amount?.toJson(),
      if (note.isNotEmpty || part.hadNote) 'note': note.isEmpty ? null : note,
      if (part.saysProject) 'project_id': part.projectId,
      if (part.saysCostCenter) 'cost_center_id': part.costCenterId,
    };
  }

  static bool _saysNothing(Object? value) => value == null || (value is List && value.isEmpty);

  static bool _isBlank(Object? line) => line is Json && line.values.every((value) => value == null);

  /// The body for a new transaction, without what nobody filled in.
  Json created({required String base, required TransactionStatus status}) => {
    for (final MapEntry(:key, :value) in fields(base: base).entries)
      if (!_saysNothing(value) && !(key == 'lines' && !isSplit && _isBlank((value! as List).first))) key: value,
    'status': status.api,
  };

  /// What is different from [before], for a change.
  Json changedFrom(EntryDraft before, {required String base}) {
    final (was, now) = (before.fields(base: base), fields(base: base));
    final changes = {
      for (final MapEntry(:key, :value) in now.entries)
        if (!was.containsKey(key) || jsonEncode(was[key]) != jsonEncode(value)) key: value,
    };
    // What arrives in another currency belongs to what left and to the two accounts.
    if (now.containsKey('received') && ['from_account_id', 'to_account_id', 'amount'].any(changes.containsKey)) {
      changes['received'] = now['received'];
    }
    return changes;
  }

  /// The projects its parts are for. More than one when they differ, and null among them for a part without one.
  Set<String?> get projectIds => isTransfer ? const {} : {for (final part in parts) part.projectId};

  /// The same for what they are a cost of.
  Set<String?> get costCenterIds => isTransfer ? const {} : {for (final part in parts) part.costCenterId};

  /// The content of a template: no day, no rate, no status, and nothing it is for, because it is used for one after the other.
  Json template() => {
    'type': type.name,
    for (final MapEntry(:key, :value) in fields(base: '').entries)
      if (!const {'type', 'occurred_on', 'fx_typed', 'lines'}.contains(key) && !_saysNothing(value)) key: value,
    if (!isTransfer)
      if ([for (final part in parts) _forTemplate(_line(part))] case final lines when isSplit || lines.first.isNotEmpty)
        'lines': lines,
  };

  static Json _forTemplate(Json line) => {
    for (final MapEntry(:key, :value) in line.entries)
      if (!const {'id', 'project_id', 'cost_center_id'}.contains(key) && value != null) key: value,
  };

  /// Whether anything is different, for the question about leaving.
  String get signature => jsonEncode([fields(base: ''), type.name, received?.toJson(), day, status.api]);
}
