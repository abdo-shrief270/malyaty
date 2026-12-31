import '../../../core/text/digits.dart';
import 'decimal.dart';

/// Digits with a comma every three before the point: `1,250.5`. Takes what is typed so far, such as `1250.` too.
String groupThousands(String plain) {
  final point = plain.indexOf('.');
  final whole = point < 0 ? plain : plain.substring(0, point);
  final buffer = StringBuffer();
  for (var i = 0; i < whole.length; i++) {
    if (i > 0 && (whole.length - i) % 3 == 0) buffer.write(',');
    buffer.write(whole[i]);
  }
  return '$buffer${point < 0 ? '' : plain.substring(point)}';
}

/// A number of zero or more as somebody typed it.
class TypedNumber {
  const TypedNumber({required this.whole, required this.fraction, this.comma = false, this.asDecimal});

  /// Without zeros in front: `0`, `1250`.
  final String whole;

  /// The digits after the decimal sign, all that were typed: `1.250` has three.
  final String fraction;

  /// There was a comma in it, which can be read in two ways: say which one was taken.
  final bool comma;

  /// The other way to read a comma that was taken for one between thousands: `12.505` for `12,505`. Null when there is
  /// only one way.
  final TypedNumber? asDecimal;

  Decimal get value => Decimal.tryParse(plain)!;

  /// `1250.50`
  String get plain => fraction.isEmpty ? whole : '$whole.$fraction';

  /// `1,250.50`, which reads as the same number again.
  String get grouped => groupThousands(plain);
}

/// Reads a number the way people write it, and the way the web does (`readNumber` in
/// apps/web/layers/currency/app/utils/decimals.ts; the tests of both hold the same table). Western, Arabic and Persian
/// digits, `.` or `٫` for the decimals, and `,`, `٬`, `'` or a space between thousands. A comma that can separate
/// thousands does (`1,250`); one that cannot is a decimal comma (`12,5`, `0,500`), because the keypad of a phone set to
/// some countries has no other sign. Null when it is no number, and when nobody could say which (`1.250,50`).
TypedNumber? readNumber(String text) {
  final tidy = tidyNumber(text).trim();
  if (tidy.length > 60) return null;
  final grouped = _grouped.firstMatch(tidy);
  final plain = grouped ?? _plain.firstMatch(tidy) ?? _decimalComma.firstMatch(tidy);
  if (plain == null) return null;
  final whole = plain[1]!.replaceAll(RegExp(r'\D'), '');
  final fraction = plain.namedGroup('fraction') ?? '';
  if (whole.isEmpty && fraction.isEmpty) return null;
  final parts = _oneComma.firstMatch(tidy);
  return TypedNumber(
    whole: _withoutZeros(whole),
    fraction: fraction,
    comma: tidy.contains(','),
    asDecimal: parts == null ? null : TypedNumber(whole: parts[1]!, fraction: parts[2]!),
  );
}

final _grouped = RegExp(r"^([1-9]\d{0,2}(?:([,٬' ])\d{3})(?:\2\d{3})*)(?:\.(?<fraction>\d*))?$");
final _plain = RegExp(r'^(\d*)(?:\.(?<fraction>\d*))?$');
final _decimalComma = RegExp(r'^(\d*),(?<fraction>\d*)$');
final _oneComma = RegExp(r'^([1-9]\d{0,2}),(\d{3})$');

String _withoutZeros(String whole) {
  final short = whole.replaceFirst(RegExp('^0+'), '');
  return short.isEmpty ? '0' : short;
}

/// [text] with Western digits and one sign for each purpose, and without the direction marks that come along when an
/// amount is copied from a page.
String tidyNumber(String text) =>
    westernDigits(text)
        .replaceAll(RegExp('[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]'), '')
        .replaceAll('\u066B', '.')
        .replaceAll('\u060C', ',')
        .replaceAll('\u2019', "'")
        .replaceAll(RegExp(r'\s'), ' ');

/// Whether [text] is no number yet and more digits can make it one: `.`, `1,250,5`.
bool isUnfinished(String text) =>
    readNumber(text) == null && ['0', '00', '000'].any((digits) => readNumber('$text$digits') != null);

/// The number typed in a field, or null when there is none yet.
Decimal? typedDecimal(String text) => readNumber(text)?.value;

/// Why a typed number is no amount.
enum AmountProblem { notANumber, tooManyDecimals, tooLarge }

/// The largest amount the API takes, in minor units.
const largestAmount = 9007199254740991;

/// What is typed in an amount field, in minor units of a currency with [exponent] decimals. Both are null while the
/// field is empty. Nothing is rounded, and the decimals count as they were typed: `1.250` in EGP has one too many,
/// because whoever typed it more likely meant a thousand than 1.25.
({int? amount, AmountProblem? problem}) typedAmount(String text, {required int exponent}) {
  if (text.trim().isEmpty) return (amount: null, problem: null);
  final typed = readNumber(text);
  if (typed == null) return (amount: null, problem: AmountProblem.notANumber);
  if (typed.fraction.length > exponent) return (amount: null, problem: AmountProblem.tooManyDecimals);
  final units = typed.value.inUnits(exponent)!;
  if (units > BigInt.from(largestAmount)) return (amount: null, problem: AmountProblem.tooLarge);
  return (amount: units.toInt(), problem: null);
}

/// [amount] minor units as the field shows them: `1,250.50`, `4,250`.
String amountToType(int amount, {required int exponent}) {
  final number = Decimal(BigInt.from(amount.abs()), exponent);
  final plain = '$number';
  // An amount has all its decimals or none.
  return groupThousands(number.scale == 0 ? plain : plain.padRight(plain.length + exponent - number.scale, '0'));
}
