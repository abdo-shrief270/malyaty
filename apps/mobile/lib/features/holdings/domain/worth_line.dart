import 'dart:math' as math;
import 'dart:ui' show Offset;

// The geometry of a line over time, in parts of its width and height. Amounts only become lengths here: no amount anybody
// reads is worked out from them.

/// An amount on a day, in minor units.
typedef WorthPoint = ({String day, int amount});

/// How the values beside the grid are written: all of them in thousands or millions when they are that large.
enum TickScale {
  whole(1, ''),
  thousands(1000, 'k'),
  millions(1000000, 'M');

  const TickScale(this.by, this.mark);

  final int by;
  final String mark;
}

/// Where a line goes: from 0 to 1, from the left and from the top.
class WorthLine {
  const WorthLine._({required this.places, required this.floor, required this.ticks, required this.scale});

  /// [points] has the earliest first, and at least one. [unit] is how many minor units one of the currency has.
  factory WorthLine(List<WorthPoint> points, {required int unit}) {
    final values = [for (final point in points) point.amount / unit];
    final (least, most) = (values.reduce(math.min), values.reduce(math.max));
    // A line that hardly moves is not blown up to a mountain, and one that does not move at all still has a place.
    final spread = [most - least, most.abs() * 0.02, 1.0].reduce(math.max);
    final low = least >= 0 ? math.max(0.0, least - spread * 0.25) : least - spread * 0.25;
    final high = most + spread * 0.35;
    double yOf(double value) => 1 - (value - low) / (high - low);
    final days = [for (final point in points) DateTime.parse('${point.day}T00:00:00Z').millisecondsSinceEpoch];
    final wide = days.last - days.first;
    final step = _roundStep((high - low) / 4);
    final ticks = [
      for (var at = (low / step).ceil(); at * step <= high; at++) (y: yOf((at * step).toDouble()), value: at * step),
    ];
    final largest = ticks.fold(0, (largest, tick) => math.max(largest, tick.value.abs()));
    return WorthLine._(
      places: [
        for (final (at, value) in values.indexed) Offset(wide > 0 ? (days[at] - days.first) / wide : 0.5, yOf(value)),
      ],
      floor: low < 0 ? yOf(math.min(0, high)) : 1,
      ticks: ticks,
      scale: largest >= 1000000
          ? TickScale.millions
          : largest >= 10000
          ? TickScale.thousands
          : TickScale.whole,
    );
  }

  final List<Offset> places;

  /// What the area under the line stands on: zero when that is in sight, or else the bottom.
  final double floor;

  /// The lines of the grid, in whole units of the currency.
  final List<({double y, int value})> ticks;
  final TickScale scale;

  /// What stands beside a line of the grid: `920k`, `1.5M`.
  String write(int value) {
    final (by, sign) = (scale.by, value < 0 ? '-' : '');
    final hundredths = (value.abs() * 100 + by ~/ 2) ~/ by;
    final rest = (hundredths % 100).toString().padLeft(2, '0').replaceFirst(RegExp(r'0+$'), '');
    final whole = '${hundredths ~/ 100}'.replaceAllMapped(RegExp(r'(?<=\d)(?=(\d{3})+$)'), (_) => ',');
    return '$sign$whole${rest.isEmpty ? '' : '.$rest'}${scale.mark}';
  }

  /// The point nearest to [x].
  int nearest(double x) {
    var best = 0;
    for (final (at, place) in places.indexed) {
      if ((place.dx - x).abs() < (places[best].dx - x).abs()) best = at;
    }
    return best;
  }
}

/// 1, 2 or 5 and as many zeros as it takes, and at least [least]. Below one there is no step: the values are whole.
int _roundStep(double least) {
  for (var power = 1; ; power *= 10) {
    for (final digit in const [1, 2, 5]) {
      if (digit * power >= least) return digit * power;
    }
  }
}
