import '../../currency/currency_feature.dart' show typedDecimal;

// What the lines of an invoice come to, in whole minor units as the API works it out (invoicing.yaml), so that the form
// says the same as the answer. Quantities are hundredths: "2.5" is 250. The products are larger than an `int` holds.

/// The most the API takes in one amount.
const maxInvoiceAmount = 999999999999999;

/// The hundredths of a quantity as it is typed: more than zero, at most two decimals and nine digits before them. Null
/// when it is none.
int? readQuantity(String text) {
  final hundredths = typedDecimal(text)?.inUnits(2);
  if (hundredths == null || hundredths <= BigInt.zero || hundredths >= BigInt.from(100000000000)) return null;
  return hundredths.toInt();
}

/// As the API writes it, with no decimals or with both: `1`, `2.50`.
String quantityText(int hundredths) {
  final rest = hundredths % 100;
  return '${hundredths ~/ 100}${rest == 0 ? '' : '.${'$rest'.padLeft(2, '0')}'}';
}

/// Minutes as hundredths of an hour, half of one rounded up: 50 minutes are 83.
int hoursOf(int minutes) => (minutes * 10 + 3) ~/ 6;

/// [hundredths] times the price of one, half a unit rounded up. Null when it is more than an amount can be.
int? lineAmount(int hundredths, int unit) =>
    _amount((BigInt.from(hundredths) * BigInt.from(unit) + BigInt.from(50)) ~/ BigInt.from(100));

/// Null when the sum is more than an amount can be.
int? sumOfAmounts(Iterable<int> amounts) =>
    _amount(amounts.fold(BigInt.zero, (sum, amount) => sum + BigInt.from(amount)));

int? _amount(BigInt amount) => amount > BigInt.from(maxInvoiceAmount) ? null : amount.toInt();

/// The same digits in a currency with other decimals ([from] and [to]): what was typed as 10.00 stays 10.00. Null when it
/// has decimals the other one does not know.
int? withExponent(int amount, {required int from, required int to}) {
  final factor = BigInt.from(10).pow((from - to).abs());
  final whole = BigInt.from(amount);
  if (from <= to) return _amount(whole * factor);
  return whole % factor == BigInt.zero ? (whole ~/ factor).toInt() : null;
}
