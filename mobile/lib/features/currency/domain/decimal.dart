/// A decimal number of zero or more, exact. Rates and typed amounts are read into this and never into a double.
class Decimal implements Comparable<Decimal> {
  Decimal._(this.unscaled, this.scale);

  /// `unscaled / 10^scale`, without the zeros at its end.
  factory Decimal(BigInt unscaled, int scale) {
    while (scale > 0 && unscaled % _ten == BigInt.zero) {
      unscaled ~/= _ten;
      scale--;
    }
    return Decimal._(unscaled, scale);
  }

  final BigInt unscaled;

  /// How many decimals it has.
  final int scale;

  static final _ten = BigInt.from(10);
  static final one = Decimal._(BigInt.one, 0);

  /// `54.23`, `54.` and `.5`; null for anything else, such as a sign, an exponent or a separator of thousands.
  static Decimal? tryParse(String text) {
    final match = RegExp(r'^(\d*)\.?(\d*)$').firstMatch(text);
    final digits = match == null ? '' : '${match[1]}${match[2]}';
    return digits.isEmpty ? null : Decimal(BigInt.parse(digits), match![2]!.length);
  }

  bool get isZero => unscaled == BigInt.zero;

  /// How many times `10^-decimals` it is, or null when it has more decimals than that.
  BigInt? inUnits(int decimals) => scale > decimals ? null : unscaled * _ten.pow(decimals - scale);

  /// Half away from zero.
  Decimal rounded(int decimals) {
    if (scale <= decimals) return this;
    final step = _ten.pow(scale - decimals);
    return Decimal((unscaled * BigInt.two + step) ~/ (step * BigInt.two), decimals);
  }

  @override
  int compareTo(Decimal other) => (unscaled * _ten.pow(other.scale)).compareTo(other.unscaled * _ten.pow(scale));

  @override
  bool operator ==(Object other) => other is Decimal && compareTo(other) == 0;

  @override
  int get hashCode => Object.hash(unscaled, scale);

  /// Plain, as the API takes it: `54.23`.
  @override
  String toString() {
    if (scale == 0) return unscaled.toString();
    final digits = unscaled.toString().padLeft(scale + 1, '0');
    final point = digits.length - scale;
    return '${digits.substring(0, point)}.${digits.substring(point)}';
  }
}
