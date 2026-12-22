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

/// The number in a field that `NumberInputFormatter` keeps tidy, or null when there is none yet.
Decimal? typedDecimal(String text) => Decimal.tryParse(text.replaceAll(',', ''));

/// The character a key of the keypad stands for: a digit, a point, or null for a key that means nothing here. A phone
/// shows the separator of its own region, so a comma that was typed is a point.
String? typedCharacter(String character) {
  final western = westernDigits(character);
  if (RegExp(r'^\d$').hasMatch(western)) return western;
  return const {'.', ',', '\u066B', '\u060C'}.contains(character) ? '.' : null;
}

/// A number that was pasted, as plain digits with a point: `1,250.50`, `١٬٢٥٠٫٥٠`, `1.250,50` and `EGP 1,250.50` are all
/// `1250.50`. Null when it is not clearly one number of zero or more. A comma alone separates thousands where it can
/// (`1,250`), as the app itself writes them, and decimals where it cannot (`12,5`).
String? pastedNumber(String text) {
  final clean = westernDigits(text).replaceAll(RegExp("[\\s\u200E\u200F\u061C\u2066-\u2069\u066C'’]"), '');
  var start = clean.indexOf(RegExp(r'\d'));
  if (start < 0) return null;
  final end = clean.lastIndexOf(RegExp(r'\d')) + 1;
  // `.50`, but not the point of `ج.م.50`.
  if (start > 0 && '.,\u066B'.contains(clean[start - 1])) {
    if (start == 1 || !RegExp(r'\p{L}', unicode: true).hasMatch(clean[start - 2])) start--;
  }
  if (RegExp('[-−–]').hasMatch(clean.substring(0, start) + clean.substring(end))) return null;
  final number = clean.substring(start, end);

  final grouped = RegExp(r'^[1-9]\d{0,2}(,\d{3})+$');
  String? plain;
  if (number.contains('\u066B')) {
    plain = number.replaceAll(',', '').replaceAll('\u066B', '.');
  } else if (number.contains('.') && number.contains(',')) {
    // Whichever stands last separates the decimals.
    plain = number.lastIndexOf('.') > number.lastIndexOf(',')
        ? number.replaceAll(',', '')
        : number.replaceAll('.', '').replaceAll(',', '.');
  } else if (grouped.hasMatch(number)) {
    plain = number.replaceAll(',', '');
  } else if (grouped.hasMatch(number.replaceAll('.', ',')) && '.'.allMatches(number).length > 1) {
    plain = number.replaceAll('.', '');
  } else {
    plain = number.replaceAll(',', '.');
  }
  return RegExp(r'^\d*(\.\d*)?$').hasMatch(plain) ? plain : null;
}

/// Why a typed number is no amount.
enum AmountProblem { tooManyDecimals, tooLarge }

/// The largest amount the API takes, in minor units.
const largestAmount = 9007199254740991;

/// What is typed in an amount field, in minor units of a currency with [exponent] decimals. Both are null while there
/// is no number yet. Nothing is rounded: a third decimal of an amount in EGP is a problem, not a piastre.
({int? amount, AmountProblem? problem}) typedAmount(String text, {required int exponent}) {
  final number = typedDecimal(text);
  if (number == null) return (amount: null, problem: null);
  final units = number.inUnits(exponent);
  if (units == null) return (amount: null, problem: AmountProblem.tooManyDecimals);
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
