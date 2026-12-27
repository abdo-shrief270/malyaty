import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../transactions/transactions_feature.dart' show TransactionStatus;

/// The transaction that records a difference, and what became of it.
typedef Correction = ({String transactionId, TransactionStatus status});

Correction? _correction(Object? value) {
  final json = asJson(value);
  return json.isEmpty
      ? null
      : (transactionId: asString(json['transaction_id']), status: TransactionStatus.parse(json['status']));
}

/// `GET /accounts/{id}/balance`: what the app has at the end of a day.
class BalanceOnDay {
  const BalanceOnDay({required this.day, required this.balance, this.waiting});

  factory BalanceOnDay.fromJson(Json json) => BalanceOnDay(
    day: asString(json['on']),
    balance: Money.fromJson(asJson(json['balance'])),
    waiting: _correction(json['waiting_adjustment']),
  );

  /// `YYYY-MM-DD`
  final String day;

  /// With the sign of the account's balance.
  final Money balance;

  /// The correction of an earlier check that is not in the balance yet. Nothing can be compared while there is one.
  final Correction? waiting;
}

/// One comparison of an account's balance with the real one.
class Reconciliation {
  const Reconciliation({
    required this.id,
    required this.day,
    required this.real,
    required this.difference,
    this.note,
    this.correction,
  });

  factory Reconciliation.fromJson(Json json) => Reconciliation(
    id: asString(json['id']),
    day: asString(json['statement_on']),
    real: Money.fromJson(asJson(json['statement_balance'])),
    difference: Money.fromJson(asJson(json['difference'])),
    note: asStringOrNull(json['note']),
    correction: _correction(json['adjustment']),
  );

  final String id;

  /// The day that was compared, `YYYY-MM-DD`.
  final String day;

  /// What there really was, with the sign of the account's balance.
  final Money real;

  /// Above zero when there was more than the app knew of.
  final Money difference;
  final String? note;

  /// Null when it matched, or when the transaction is gone.
  final Correction? correction;
}
