import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import 'transaction.dart';

/// What somebody records often, to be recorded again with one tap (`TransactionTemplate` in
/// packages/contracts/openapi/transactions.yaml).
class Template {
  const Template({
    required this.id,
    required this.name,
    required this.payload,
    this.isShared = false,
    this.isFavorite = false,
    this.canUpdate = false,
    this.canShare = false,
    this.canDelete = false,
  });

  factory Template.fromJson(Json json) {
    final can = asJson(json['can']);
    return Template(
      id: asString(json['id']),
      name: asString(json['name']),
      payload: asJson(json['payload']),
      isShared: asBool(json['is_shared']),
      isFavorite: asBool(json['is_favorite']),
      canUpdate: asBool(can['update']),
      canShare: asBool(can['share']),
      canDelete: asBool(can['delete']),
    );
  }

  /// The same with [fields] of a new transaction instead of its own, such as an amount that was asked for.
  Template having(Json fields) => Template(
    id: id,
    name: name,
    payload: {...payload, ...fields},
    isShared: isShared,
    isFavorite: isFavorite,
    canUpdate: canUpdate,
    canShare: canShare,
    canDelete: canDelete,
  );

  /// The part the list shows. Only this is kept on the phone.
  static Json forPhone(Json json) {
    final payload = asJson(json['payload']);
    return {
      for (final key in const ['id', 'name', 'is_shared', 'is_favorite']) key: json[key],
      'payload': {
        for (final key in const ['type', 'amount'])
          if (payload[key] != null) key: payload[key],
      },
    };
  }

  final String id;
  final String name;

  /// What it fills in, in the fields of a new transaction. Only those it has.
  final Json payload;

  /// Everybody in the workspace may use it.
  final bool isShared;
  final bool isFavorite;
  final bool canUpdate;

  /// Whether the user may decide who sees it.
  final bool canShare;
  final bool canDelete;

  TransactionType get type => TransactionType.parse(payload['type']);

  Money? get amount => _money('amount');

  /// What arrives, of a transfer between two currencies.
  Money? get received => _money('received');

  Money? _money(String key) => payload[key] is Json ? Money.fromJson(asJson(payload[key])) : null;

  /// The first account, or null when it has none. When it is shared, one that became private was taken out of it.
  String? get accountId => asStringOrNull(payload[type == TransactionType.transfer ? 'from_account_id' : 'account_id']);

  /// Only of a transfer.
  String? get toAccountId => asStringOrNull(payload['to_account_id']);

  bool get hasAccounts => accountId != null && (type != TransactionType.transfer || toAccountId != null);

  /// Whether the amount is divided over categories.
  bool get isSplit => asJsonList(payload['lines']).length > 1;
}

const maxTemplateName = 100;
