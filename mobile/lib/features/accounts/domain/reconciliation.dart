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

/// A correction that is not in the balance yet: the day that was compared, and what it will change the balance by.
typedef WaitingCorrection = ({Correction correction, String day, Money difference});

WaitingCorrection? _waitingCorrection(Object? value) => switch (_correction(value)) {
  null => null,
  final correction => (
    correction: correction,
    day: asString(asJson(value)['statement_on']),
    difference: Money.fromJson(asJson(asJson(value)['difference'])),
  ),
};

/// `GET /accounts/{id}/balance`: what the app has at the end of a day.
class BalanceOnDay {
  const BalanceOnDay({required this.day, required this.balance, this.waiting});

  factory BalanceOnDay.fromJson(Json json) => BalanceOnDay(
    day: asString(json['on']),
    balance: Money.fromJson(asJson(json['balance'])),
    waiting: _waitingCorrection(json['waiting_adjustment']),
  );

  /// `YYYY-MM-DD`
  final String day;

  /// With the sign of the account's balance.
  final Money balance;

  /// The correction of an earlier check that is not in the balance yet. Nothing can be compared while there is one.
  final WaitingCorrection? waiting;
}

/// One comparison of an account's balance with the real one.
class Reconciliation {
  const Reconciliation({
    required this.id,
    required this.day,
    required this.real,
    required this.app,
    required this.difference,
    this.note,
    this.correction,
  });

  factory Reconciliation.fromJson(Json json) => Reconciliation(
    id: asString(json['id']),
    day: asString(json['statement_on']),
    real: Money.fromJson(asJson(json['statement_balance'])),
    app: Money.fromJson(asJson(json['app_balance'])),
    difference: Money.fromJson(asJson(json['difference'])),
    note: asStringOrNull(json['note']),
    correction: _correction(json['adjustment']),
  );

  final String id;

  /// The day that was compared, `YYYY-MM-DD`.
  final String day;

  /// What there really was, with the sign of the account's balance.
  final Money real;

  /// What the app had for that day then, with the same sign.
  final Money app;

  /// Above zero when there was more than the app knew of.
  final Money difference;
  final String? note;

  /// Null when it matched, or when the transaction is gone.
  final Correction? correction;
}
