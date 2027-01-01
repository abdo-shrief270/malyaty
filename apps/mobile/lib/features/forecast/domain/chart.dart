import 'dart:math' as math;

// Where the lines of the balance stand. Amounts are minor units: they are only divided to place a point, never to show or
// to add up an amount.

/// What the numbers beside the grid count in.
enum ChartUnit {
  one(1, ''),
  k(1000, 'k'),
  m(1000000, 'm');

  const ChartUnit(this.size, this.suffix);

  final int size;
  final String suffix;
}

/// The lines of the grid: round numbers, always with zero, a little more than what is shown. [unit] is one whole of the
/// currency in minor units.
class ChartGrid {
  factory ChartGrid(Iterable<int> values, {required int unit}) {
    final least = values.fold(0, math.min);
    final most = values.fold(0, math.max);
    final rough = math.max((most - least) / 3, unit.toDouble());
    var power = 1;
    while (power * 10 <= rough) {
      power *= 10;
    }
    final step = const [1, 2, 5, 10].firstWhere((nice) => nice * power >= rough, orElse: () => 10) * power;
    final below = (-least + step - 1) ~/ step;
    final above = math.max((most + step - 1) ~/ step, least < 0 ? 0 : 1);
    return ChartGrid._([for (var at = -below; at <= above; at++) at * step], step, unit);
  }

  const ChartGrid._(this.ticks, this._step, this._unit);

  /// From the lowest up, in minor units.
  final List<int> ticks;
  final int _step;
  final int _unit;

  /// From the top: 0 to 1.
  double at(int value) => (ticks.last - value) / (ticks.last - ticks.first);

  ChartUnit get counts {
    final whole = _step ~/ _unit;
    return whole >= ChartUnit.m.size
        ? ChartUnit.m
        : whole >= ChartUnit.k.size
        ? ChartUnit.k
        : ChartUnit.one;
  }

  /// `20k`, `1.5m`, `1,500`.
  String words(int tick) {
    final size = _unit * counts.size;
    final tenths = (tick.abs() * 10 + size ~/ 2) ~/ size;
    final whole = '${tenths ~/ 10}'.replaceAllMapped(RegExp(r'(?<=\d)(?=(\d{3})+$)'), (_) => ',');
    final rest = tenths % 10 == 0 ? '' : '.${tenths % 10}';
    return '${tick < 0 ? '-' : ''}$whole$rest${tick == 0 ? '' : counts.suffix}';
  }
}

/// The days that get a name under the chart: first ones of months, not too close to its ends.
List<int> monthStarts(List<String> days) {
  final firsts = [
    for (final (index, day) in days.indexed)
      if (index > 0 && day.endsWith('-01')) index,
  ];
  final every = firsts.length > 7
      ? 3
      : firsts.length > 4
      ? 2
      : 1;
  return [
    for (final (at, index) in firsts.indexed)
      if (at % every == every - 1 && index / (days.length - 1) >= 0.17 && index / (days.length - 1) <= 0.83) index,
  ];
}
