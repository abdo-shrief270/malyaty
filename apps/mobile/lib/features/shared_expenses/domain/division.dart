import '../../currency/currency_feature.dart' show typedDecimal;

/// Divides an amount in minor units by weights, as the API does (packages/contracts/openapi/shared_expenses.yaml): every
/// part is rounded down, then one minor unit goes to each of those that lost the most by it, the first ones first. The
/// parts add up to the amount. In whole numbers throughout: the amount times a weight can be more than an `int` holds.
List<int> divideAmount(int total, List<int> weights) {
  final whole = BigInt.from(weights.fold(0, (sum, weight) => sum + weight));
  if (whole == BigInt.zero) return [for (final _ in weights) 0];
  final exact = [for (final weight in weights) BigInt.from(total) * BigInt.from(weight)];
  final parts = [for (final one in exact) (one ~/ whole).toInt()];
  final left = total - parts.fold<int>(0, (sum, part) => sum + part);
  final order = [for (var at = 0; at < weights.length; at++) at]
    ..sort((a, b) {
      final lost = (exact[b] % whole).compareTo(exact[a] % whole);
      // `List.sort` does not keep the order of those that lost as much.
      return lost != 0 ? lost : a.compareTo(b);
    });
  for (final at in order.take(left)) {
    parts[at]++;
  }
  return parts;
}

/// All of it, in hundredths of a percent.
const wholePercent = 10000;

/// `33.33` as 3333 hundredths, read as people type it. Null when it is no percentage with at most two decimals.
int? readPercent(String text) {
  final hundredths = typedDecimal(text.replaceAll(RegExp('[%٪]'), ''))?.inUnits(2);
  return hundredths == null || hundredths > BigInt.from(wholePercent) ? null : hundredths.toInt();
}

/// 3333 as `33.33`, 5000 as `50`: how the API takes it.
String percentText(int hundredths) {
  final (whole, rest) = (hundredths ~/ 100, hundredths % 100);
  return rest == 0 ? '$whole' : '$whole.${'$rest'.padLeft(2, '0')}';
}
