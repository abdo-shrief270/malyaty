import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/chart.dart';
import '../domain/forecast.dart';
import 'words.dart';

/// A day with a dot and words: the one with the least money.
typedef ChartMark = ({int index, bool isSecond, String text});

/// A balance day by day, from left to right in both languages. It stays as it is until the day something moves. [second] is
/// the same with a change, as a dashed line. A finger on it says one day at a time, and a screen reader goes through the
/// days with its adjust gesture.
class BalanceChart extends ConsumerStatefulWidget {
  const BalanceChart({
    super.key,
    required this.points,
    required this.words,
    required this.label,
    this.second,
    this.names,
    this.marks = const [],
    this.lastLabel,
    this.head,
  });

  /// The first day is today.
  final List<DayBalance> points;
  final AheadWords words;
  final String label;

  /// One amount for each of the days.
  final List<Money>? second;

  /// What the two lines are.
  final (String, String)? names;
  final List<ChartMark> marks;

  /// Instead of the last day under it.
  final String? lastLabel;

  /// Above it, with the words for what its numbers count in.
  final Widget Function(BuildContext context, String unit)? head;

  @override
  ConsumerState<BalanceChart> createState() => _BalanceChartState();
}

class _BalanceChartState extends ConsumerState<BalanceChart> {
  static const _height = 220.0;

  /// The day under the finger.
  int? _at;

  @override
  void didUpdateWidget(BalanceChart old) {
    super.didUpdateWidget(old);
    // Another answer: the same place is another day, or another amount.
    if (old.points != widget.points || old.second != widget.second) _at = null;
  }

  int get _last => widget.points.length - 1;

  void _go(int? to) {
    final at = to?.clamp(0, _last);
    if (at != _at) setState(() => _at = at);
  }

  String _dayName(int index) => index == 0 && !widget.words.isOld
      ? context.t('forecast.when.today')
      : widget.words.longDay(widget.points[index].on);

  /// `15 January: EGP 20,000`, and with two lines what each of them is.
  String _spoken(int index) {
    final format = widget.words.format.format;
    final first = format(widget.points[index].balance);
    final second = widget.second;
    final said = second == null || widget.names == null
        ? first
        : '${widget.names!.$1}, $first; ${widget.names!.$2}, ${format(second[index])}';
    return '${_dayName(index)}: $said';
  }

  @override
  Widget build(BuildContext context) {
    final formatter = widget.words.format;
    final points = widget.points;
    final currency = points.first.balance.currency;
    final exponent = formatter.exponentOf(currency);
    final unit = math.pow(10, exponent).toInt();
    final first = [for (final point in points) point.balance.amount];
    final second = widget.second == null ? null : [for (final amount in widget.second!) amount.amount];
    final grid = ChartGrid([...first, ...?second], unit: unit);
    final direction = Directionality.of(context);
    // Large text gets larger here too, as far as there is room.
    final scaler = MediaQuery.textScalerOf(context).clamp(maxScaleFactor: 1.3);
    final painter = _ChartPainter(
      first: first,
      second: second,
      grid: grid,
      marks: widget.marks,
      at: _at,
      // While amounts are hidden the line has its shape, and no numbers.
      ticks: [for (final tick in grid.ticks) formatter.hidden ? '' : grid.words(tick)],
      days: [
        (index: 0, text: widget.words.isOld ? widget.words.day(points.first.on) : context.t('forecast.when.today')),
        if (_last > 0) (index: _last, text: widget.lastLabel ?? widget.words.day(points.last.on)),
        if (widget.lastLabel == null)
          for (final index in monthStarts([for (final point in points) point.on]))
            (index: index, text: widget.words.day(points[index].on)),
      ],
      textDirection: direction,
      scaler: scaler,
    );
    final at = _at;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.head case final head?) ...[
          head(
            context,
            context.t('forecast.chart.unit.${grid.counts.name}', {'currency': formatter.currencyLabel(currency)}),
          ),
          const SizedBox(height: AppSpacing.md),
        ],
        Semantics(
          container: true,
          label: widget.label,
          value: _spoken(at ?? 0),
          increasedValue: _spoken(math.min((at ?? 0) + 1, _last)),
          decreasedValue: _spoken(math.max((at ?? 0) - 1, 0)),
          onIncrease: () => _go((at ?? 0) + 1),
          onDecrease: () => _go((at ?? 0) - 1),
          excludeSemantics: true,
          child: LayoutBuilder(
            builder: (context, constraints) {
              final size = Size(constraints.maxWidth, _height + _ChartPainter.topRoom + painter.bottomRoom);
              final plot = painter.plotIn(size);
              void follow(Offset finger) => _go(((finger.dx - plot.left) / plot.width * _last).round());
              return GestureDetector(
                key: const Key('chart-days'),
                behavior: HitTestBehavior.opaque,
                onTapUp: (details) {
                  final before = _at;
                  follow(details.localPosition);
                  // The same day once more puts it away.
                  if (before != null && before == _at) _go(null);
                },
                onHorizontalDragStart: (details) => follow(details.localPosition),
                onHorizontalDragUpdate: (details) => follow(details.localPosition),
                child: SizedBox.fromSize(
                  size: size,
                  child: Stack(
                    textDirection: TextDirection.ltr,
                    children: [
                      Positioned.fill(child: CustomPaint(painter: painter)),
                      if (at != null)
                        Positioned(
                          top: plot.top,
                          left: painter.x(at, plot) > plot.center.dx ? null : painter.x(at, plot) + AppSpacing.md,
                          right: painter.x(at, plot) > plot.center.dx
                              ? size.width - painter.x(at, plot) + AppSpacing.md
                              : null,
                          child: ConstrainedBox(
                            constraints: BoxConstraints(maxWidth: plot.width / 2 - AppSpacing.md),
                            child: _DayTip(
                              day: _dayName(at),
                              rows: [
                                (name: widget.names?.$1, amount: points[at].balance),
                                if (widget.second case final second?) (name: widget.names?.$2, amount: second[at]),
                              ],
                            ),
                          ),
                        ),
                    ],
                  ),
                ),
              );
            },
          ),
        ),
        if (widget.names case (final first, final second) when widget.second != null)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: Wrap(
              spacing: AppSpacing.lg,
              runSpacing: AppSpacing.xs,
              children: [
                _Legend(first, color: AppColors.primary),
                _Legend(second, color: AppColors.attention, isDashed: true),
              ],
            ),
          ),
      ],
    );
  }
}

/// The day under the finger and what is there on it.
class _DayTip extends StatelessWidget {
  const _DayTip({required this.day, required this.rows});

  final String day;
  final List<({String? name, Money amount})> rows;

  @override
  Widget build(BuildContext context) {
    final style = AppText.caption.copyWith(color: AppColors.onPrimary);
    return Container(
      key: const Key('chart-tip'),
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.md, vertical: AppSpacing.sm),
      decoration: BoxDecoration(color: AppColors.ink, borderRadius: BorderRadius.circular(AppRadius.nav)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(day, style: style),
          for (final (:name, :amount) in rows) ...[
            Consumer(
              builder: (context, ref, _) => Text(
                ref.watch(moneyFormatterProvider).format(amount),
                style: style.copyWith(fontWeight: FontWeight.w700),
              ),
            ),
            if (name != null && rows.length > 1)
              Text(name, maxLines: 2, overflow: TextOverflow.ellipsis, style: style.copyWith(fontSize: 12)),
          ],
        ],
      ),
    );
  }
}

class _Legend extends StatelessWidget {
  const _Legend(this.name, {required this.color, this.isDashed = false});

  final String name;
  final Color color;
  final bool isDashed;

  @override
  Widget build(BuildContext context) => Row(
    mainAxisSize: MainAxisSize.min,
    children: [
      SizedBox(
        width: 22,
        height: 4,
        child: Row(
          children: [
            for (var part = 0; part < (isDashed ? 3 : 1); part++) ...[
              if (part > 0) const SizedBox(width: 3),
              Expanded(
                child: DecoratedBox(
                  decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(AppRadius.pill)),
                  child: const SizedBox.expand(),
                ),
              ),
            ],
          ],
        ),
      ),
      const SizedBox(width: AppSpacing.sm),
      Flexible(
        child: Text(name, style: AppText.caption.copyWith(color: AppColors.ink)),
      ),
    ],
  );
}

class _ChartPainter extends CustomPainter {
  _ChartPainter({
    required this.first,
    required this.second,
    required this.grid,
    required this.marks,
    required this.at,
    required this.ticks,
    required this.days,
    required this.textDirection,
    required this.scaler,
  });

  final List<int> first;
  final List<int>? second;
  final ChartGrid grid;
  final List<ChartMark> marks;
  final int? at;

  /// The words of the grid's ticks.
  final List<String> ticks;

  /// The names under it, the most important first: one that has no room is left out.
  final List<({int index, String text})> days;
  final TextDirection textDirection;
  final TextScaler scaler;

  /// Above the highest line, for words of it.
  static const topRoom = 12.0;

  double get bottomRoom => scaler.scale(AppText.navLabel.fontSize!) * 1.5 + AppSpacing.sm;

  TextPainter _text(String text, TextStyle style, {double maxWidth = double.infinity}) => TextPainter(
    text: TextSpan(text: text, style: style),
    textDirection: textDirection,
    textScaler: scaler,
    maxLines: 1,
    ellipsis: '…',
  )..layout(maxWidth: maxWidth);

  static final _tick = AppText.navLabel.copyWith(
    fontWeight: FontWeight.w400,
    fontFeatures: const [FontFeature.tabularFigures()],
  );

  Rect plotIn(Size size) {
    final widest = ticks.fold(0.0, (widest, tick) => math.max(widest, _text(tick, _tick).width));
    return Rect.fromLTRB(widest + AppSpacing.sm, topRoom, size.width - 1, size.height - bottomRoom);
  }

  double x(int index, Rect plot) => first.length > 1 ? plot.left + index / (first.length - 1) * plot.width : plot.left;
  double _y(int value, Rect plot) => plot.top + grid.at(value) * plot.height;

  /// A line that stays as it is until the day something moves.
  Path _line(List<int> values, Rect plot) {
    final path = Path()..moveTo(plot.left, _y(values.first, plot));
    for (var index = 1; index < values.length; index++) {
      if (values[index] == values[index - 1]) continue;
      path
        ..lineTo(x(index, plot), _y(values[index - 1], plot))
        ..lineTo(x(index, plot), _y(values[index], plot));
    }
    return path..lineTo(plot.right, _y(values.last, plot));
  }

  static Path _dashed(Path path) {
    final dashes = Path();
    for (final metric in path.computeMetrics()) {
      for (var from = 0.0; from < metric.length; from += 11) {
        dashes.addPath(metric.extractPath(from, math.min(from + 6, metric.length)), Offset.zero);
      }
    }
    return dashes;
  }

  static Paint _stroke(Color color, double width) => Paint()
    ..style = PaintingStyle.stroke
    ..strokeWidth = width
    ..strokeJoin = StrokeJoin.round
    ..color = color;

  void _dot(Canvas canvas, Offset center, {required Color fill, required Color edge}) => canvas
    ..drawCircle(center, 5, Paint()..color = fill)
    ..drawCircle(center, 5, _stroke(edge, 2.5));

  @override
  void paint(Canvas canvas, Size size) {
    final plot = plotIn(size);
    for (final (index, value) in grid.ticks.indexed) {
      final y = _y(value, plot);
      canvas.drawLine(
        Offset(plot.left, y),
        Offset(plot.right, y),
        _stroke(value == 0 ? AppColors.muted.withValues(alpha: 0.6) : AppColors.line, 1),
      );
      final tick = _text(ticks[index], _tick);
      tick.paint(canvas, Offset(plot.left - AppSpacing.sm - tick.width, y - tick.height / 2));
    }

    final line = _line(first, plot);
    final zero = _y(0, plot);
    canvas.drawPath(
      Path.from(line)
        ..lineTo(plot.right, zero)
        ..lineTo(plot.left, zero)
        ..close(),
      Paint()..color = AppColors.primarySoft,
    );
    if (second case final second?) canvas.drawPath(_dashed(_line(second, plot)), _stroke(AppColors.attention, 2));
    canvas
      ..drawPath(line, _stroke(AppColors.primary, 2.5))
      // Today.
      ..drawLine(plot.topLeft, plot.bottomLeft, _stroke(AppColors.muted.withValues(alpha: 0.6), 1));

    _paintMarks(canvas, size, plot);
    _paintDays(canvas, size, plot);

    if (at case final at? when at < first.length) {
      final across = x(at, plot);
      canvas.drawLine(Offset(across, plot.top), Offset(across, plot.bottom), _stroke(AppColors.muted, 1));
      if (second case final second?) {
        _dot(canvas, Offset(across, _y(second[at], plot)), fill: AppColors.attention, edge: AppColors.ground);
      }
      _dot(canvas, Offset(across, _y(first[at], plot)), fill: AppColors.primary, edge: AppColors.ground);
    }
  }

  void _paintMarks(Canvas canvas, Size size, Rect plot) {
    final places = [
      for (final mark in marks) Offset(x(mark.index, plot), _y((mark.isSecond ? second! : first)[mark.index], plot)),
    ];
    final taken = <Rect>[for (final place in places) Rect.fromCircle(center: place, radius: 6)];
    for (final (index, mark) in marks.indexed) {
      final place = places[index];
      final words = mark.text;
      final style = AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w700);
      final text = _text(words, style, maxWidth: plot.width);
      final left = (place.dx > plot.center.dx ? place.dx - text.width - 9 : place.dx + 9).clamp(
        0.0,
        size.width - text.width,
      );
      Rect at(double top) => Rect.fromLTWH(left, top, text.width, text.height);
      // Under the lowest day there is nothing of its own line. Where there is no room, or the dot or the words of the other
      // one are, it goes further down, or up.
      final spots = [
        if (!mark.isSecond || marks.length == 1 || place.dy >= places.first.dy)
          for (var down = 0; down <= 1; down++) at(place.dy + 6 + down * text.height),
        for (var up = 1; up <= 3; up++) at(place.dy - 6 - up * text.height),
      ];
      final spot = spots.firstWhere(
        (spot) => spot.bottom <= plot.bottom && spot.top >= 0 && !taken.any(spot.overlaps),
        orElse: () => at(math.max(0, place.dy - 6 - text.height)),
      );
      taken.add(spot);
      final corner = spot.topLeft;
      // A rim in the colour behind it, so that no line runs through the words.
      _text(
        words,
        TextStyle(
          fontFamily: style.fontFamily,
          fontSize: style.fontSize,
          fontWeight: style.fontWeight,
          height: style.height,
          foreground: _stroke(AppColors.surface, 5),
        ),
        maxWidth: plot.width,
      ).paint(canvas, corner);
      text.paint(canvas, corner);
      _dot(canvas, place, fill: AppColors.ground, edge: mark.isSecond ? AppColors.attention : AppColors.primary);
    }
  }

  void _paintDays(Canvas canvas, Size size, Rect plot) {
    final taken = <(double, double)>[];
    for (final (:index, :text) in days) {
      final name = _text(text, _tick, maxWidth: plot.width * 0.7);
      final left = (x(index, plot) - name.width / 2).clamp(plot.left, plot.right - name.width);
      final right = left + name.width;
      if (taken.any((other) => left < other.$2 + AppSpacing.md && right > other.$1 - AppSpacing.md)) continue;
      taken.add((left, right));
      name.paint(canvas, Offset(left, plot.bottom + AppSpacing.sm));
    }
  }

  @override
  bool shouldRepaint(_ChartPainter old) => true;
}
