import '../api/json.dart';

/// An amount in minor units with its ISO 4217 currency (CLAUDE.md rule 3). Never a float: 125050 EGP is 1,250.50.
class Money {
  const Money(this.amount, this.currency);

  /// The API's shape: `{ "amount": 125050, "currency": "EGP" }`.
  factory Money.fromJson(Json json) => Money(asInt(json['amount']), asString(json['currency']));

  final int amount;
  final String currency;

  bool get isNegative => amount < 0;

  Json toJson() => {'amount': amount, 'currency': currency};

  @override
  bool operator ==(Object other) => other is Money && other.amount == amount && other.currency == currency;

  @override
  int get hashCode => Object.hash(amount, currency);

  @override
  String toString() => 'Money($amount $currency)';
}
