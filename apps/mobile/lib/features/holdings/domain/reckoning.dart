import '../../../core/money/money.dart';
import '../../currency/currency_feature.dart' show Decimal, typedDecimal;
import '../../transactions/transactions_feature.dart' show maxEntryAmount;
import 'holding.dart';

// What something comes to while somebody types it, by the rules of holdings.yaml. It is only shown: the answer of the API
// takes its place.

final _tenThousand = BigInt.from(10000);

/// [text] as the API takes a number: with no more than [whole] digits before the point and [decimals] after it.
String? _plain(String text, {required int whole, required int decimals}) {
  final number = typedDecimal(text);
  if (number == null || number.scale > decimals) return null;
  final plain = '$number';
  return plain.split('.').first.length > whole ? null : plain;
}

/// Grams above zero, or null.
String? readGrams(String text) {
  final grams = _plain(text, whole: 7, decimals: 4);
  return grams == null || Decimal.tryParse(grams)!.isZero ? null : grams;
}

/// A yearly rate in percent, or null.
String? readReturnRate(String text) => _plain(text, whole: 3, decimals: 4);

BigInt _units(String decimal) => Decimal.tryParse(decimal)!.inUnits(4)!;

/// Half up. A result out of all bounds is no amount.
Money? _amount(BigInt above, BigInt below, String currency) {
  final amount = (above * BigInt.two + below) ~/ (below * BigInt.two);
  return amount > BigInt.zero && amount <= BigInt.from(maxEntryAmount) ? Money(amount.toInt(), currency) : null;
}

/// What [grams] of gold cost at [perGram].
Money? goldWorth(String grams, Money perGram) =>
    _amount(_units(grams) * BigInt.from(perGram.amount), _tenThousand, perGram.currency);

DateTime _utc(String day) => DateTime.parse('${day}T00:00:00Z');

/// The same day some months on, or the last of a shorter month.
String monthsAfter(String day, int count) {
  final from = _utc(day);
  final last = DateTime.utc(from.year, from.month + count + 1, 0);
  final on = DateTime.utc(last.year, last.month, from.day < last.day ? from.day : last.day);
  return on.toIso8601String().substring(0, 10);
}

/// From the first day to the last in parts of a year: whole months when it is that, or else days.
(int, int)? _term(String? first, String? last) {
  if (first == null || last == null || last.compareTo(first) <= 0) return null;
  final (from, to) = (_utc(first), _utc(last));
  final months = (to.year - from.year) * 12 + to.month - from.month;
  return months > 0 && monthsAfter(first, months) == last ? (months, 12) : (to.difference(from).inDays, 365);
}

/// What a certificate or a deposit pays each time by simple interest, or null when something is missing for it.
Money? payoutOf({
  required Money put,
  required String rate,
  required PayoutFrequency frequency,
  String? first,
  String? last,
}) {
  final (parts, whole) = switch (frequency) {
    PayoutFrequency.monthly => (1, 12),
    PayoutFrequency.quarterly => (1, 4),
    PayoutFrequency.yearly => (1, 1),
    PayoutFrequency.atEnd => _term(first, last) ?? (0, 1),
  };
  return _amount(
    BigInt.from(put.amount) * _units(rate) * BigInt.from(parts),
    BigInt.from(whole) * _tenThousand * BigInt.from(100),
    put.currency,
  );
}
