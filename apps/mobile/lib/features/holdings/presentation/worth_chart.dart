import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/worth_line.dart';

int _unitOf(MoneyFormatter format, String currency) {
  var unit = 1;
  for (var i = 0; i < format.exponentOf(currency); i++) {
    unit *= 10;
  }
  return unit;
}

/// What something is worth over time: one line, from left to right in both languages (docs/06-design-system.md §5). A finger
/// on it says the day and the amount of the nearest point, and a screen reader goes from point to point. The same numbers
/// stand in a list beside it.
class WorthChart extends ConsumerStatefulWidget {
  const WorthChart({
    super.key,
    required this.points,
    required this.currency,
    required this.label,
    this.lines,
    this.endsToday = false,
  });

  /// The earliest first, at least two.
  final List<WorthPoint> points;
  final String currency;

  /// What it shows, for a screen reader.
  final String label;

  /// What else is said of the point somebody looks at.
  final List<({String text, Money amount})> Function(int at)? lines;

  /// The last point is today.
  final bool endsToday;

  @override
  ConsumerState<WorthChart> createState() => _WorthChartState();
}

class _WorthChartState extends ConsumerState<WorthChart> {
  static const double _height = 200;
  static const double _ticksWidth = 48;

  /// The point somebody looks at.
  int? _at;

  @override
  void didUpdateWidget(WorthChart old) {
    super.didUpdateWidget(old);
    if (old.points.length != widget.points.length) _at = null;
  }

  String _month(String day, {bool withYear = true}) {
    final month = context.t('date.month.${int.parse(day.substring(5, 7))}');
    return withYear ? '$month ${day.substring(0, 4)}' : month;
  }

  @override
  Widget build(BuildContext context) {
    final WorthChart(:points, :currency, :lines) = widget;
    final formatter = ref.watch(moneyFormatterProvider);
    final line = WorthLine(points, unit: _unitOf(formatter, currency));
    final last = points.length - 1;
    final at = _at ?? last;
    String amount(int at) => formatter.format(Money(points[at].amount, currency));
    String spoken(int at) =>
        context.t('worth.chart.point', {'date': formatIsoDay(context.strings, points[at].day), 'amount': amount(at)});
    final spansYears = points.first.day.substring(0, 4) != points.last.day.substring(0, 4);
    final middle = (last / 2).round();
    final quiet = AppText.navLabel.copyWith(fontWeight: FontWeight.w400, color: AppColors.muted);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        // What somebody looks at stands above the line, where no finger covers it.
        ConstrainedBox(
          constraints: const BoxConstraints(minHeight: AppSpacing.touch),
          child: Align(
            alignment: AlignmentDirectional.topStart,
            child: ExcludeSemantics(
              child: _at == null
                  ? Text(
                      context.t('worth.chart.${line.scale.name}', {'currency': formatter.currencyLabel(currency)}),
                      key: const Key('chart-unit'),
                      style: AppText.caption,
                    )
                  : Column(
                      key: const Key('chart-shown'),
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(spoken(at), style: AppText.status.copyWith(color: AppColors.ink)),
                        for (final (:text, amount: part) in lines?.call(at) ?? const <({String text, Money amount})>[])
                          Text('$text: ${formatter.format(part)}', style: AppText.caption),
                      ],
                    ),
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        Directionality(
          textDirection: TextDirection.ltr,
          child: Row(
            children: [
              // While balances are hidden the picture says only where it went.
              if (!formatter.hidden) ...[
                ExcludeSemantics(
                  child: SizedBox(
                    width: _ticksWidth,
                    height: _height,
                    child: Stack(
                      clipBehavior: Clip.none,
                      children: [
                        for (final tick in line.ticks)
                          PositionedDirectional(
                            start: 0,
                            end: 0,
                            top: tick.y * _height - 9,
                            height: 18,
                            child: FittedBox(
                              fit: BoxFit.scaleDown,
                              alignment: AlignmentDirectional.centerEnd,
                              child: Text(line.write(tick.value), style: quiet),
                            ),
                          ),
                      ],
                    ),
                  ),
                ),
                const SizedBox(width: AppSpacing.sm),
              ],
              Expanded(
                child: LayoutBuilder(
                  builder: (context, box) {
                    void look(Offset place) => setState(() => _at = line.nearest(place.dx / box.maxWidth));
                    void go(int to) => setState(() => _at = to.clamp(0, last));
                    return Semantics(
                      key: const Key('worth-chart'),
                      container: true,
                      slider: true,
                      label: widget.label,
                      value: spoken(at),
                      increasedValue: at < last ? spoken(at + 1) : null,
                      decreasedValue: at > 0 ? spoken(at - 1) : null,
                      onIncrease: at < last ? () => go(at + 1) : null,
                      onDecrease: at > 0 ? () => go(at - 1) : null,
                      child: GestureDetector(
                        behavior: HitTestBehavior.opaque,
                        onTapDown: (details) => look(details.localPosition),
                        onHorizontalDragStart: (details) => look(details.localPosition),
                        onHorizontalDragUpdate: (details) => look(details.localPosition),
                        child: CustomPaint(
                          size: Size(box.maxWidth, _height),
                          painter: _LinePainter(line, at: at, isLooking: _at != null),
                        ),
                      ),
                    );
                  },
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        ExcludeSemantics(
          child: Directionality(
            textDirection: TextDirection.ltr,
            child: Padding(
              padding: EdgeInsetsDirectional.only(start: formatter.hidden ? 0 : _ticksWidth + AppSpacing.sm),
              child: Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  for (final text in [
                    _month(points.first.day),
                    if (last > 3) _month(points[middle].day, withYear: !spansYears),
                    widget.endsToday ? context.t('worth.chart.now') : _month(points.last.day),
                  ])
                    Flexible(
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        child: Text(text, style: quiet, textDirection: Directionality.of(context)),
                      ),
                    ),
                ],
              ),
            ),
          ),
        ),
      ],
    );
  }
}

/// Only the line, as decoration beside the number it ends in.
class WorthSpark extends ConsumerWidget {
  const WorthSpark({super.key, required this.points, required this.currency});

  /// The earliest first, at least two.
  final List<WorthPoint> points;
  final String currency;

  @override
  Widget build(BuildContext context, WidgetRef ref) => ExcludeSemantics(
    child: SizedBox(
      height: 64,
      width: double.infinity,
      child: CustomPaint(
        painter: _LinePainter(
          WorthLine(points, unit: _unitOf(ref.watch(moneyFormatterProvider), currency)),
          isPlain: true,
        ),
      ),
    ),
  );
}

class _LinePainter extends CustomPainter {
  const _LinePainter(this.line, {this.at = 0, this.isLooking = false, this.isPlain = false});

  final WorthLine line;

  /// The point that has the ring.
  final int at;
  final bool isLooking;

  /// Without a grid and a ring.
  final bool isPlain;

  @override
  void paint(Canvas canvas, Size size) {
    final places = [for (final place in line.places) Offset(place.dx * size.width, place.dy * size.height)];
    final thin = Paint()
      ..color = AppColors.line
      ..strokeWidth = 1;
    final path = Path()..moveTo(places.first.dx, places.first.dy);
    for (final place in places.skip(1)) {
      path.lineTo(place.dx, place.dy);
    }
    final floor = line.floor * size.height;
    final area = Path.from(path)
      ..lineTo(places.last.dx, floor)
      ..lineTo(places.first.dx, floor)
      ..close();
    canvas.drawPath(area, Paint()..color = AppColors.primarySoft);
    if (!isPlain) {
      for (final tick in line.ticks) {
        canvas.drawLine(Offset(0, tick.y * size.height), Offset(size.width, tick.y * size.height), thin);
      }
    }
    canvas.drawPath(
      path,
      Paint()
        ..color = AppColors.primary
        ..style = PaintingStyle.stroke
        ..strokeWidth = 2.5
        ..strokeJoin = StrokeJoin.round
        ..strokeCap = StrokeCap.round,
    );
    if (isPlain) return;
    final here = places[at];
    if (isLooking) canvas.drawLine(Offset(here.dx, 0), Offset(here.dx, size.height), thin..color = AppColors.muted);
    canvas
      ..drawCircle(here, 6, Paint()..color = AppColors.ground)
      ..drawCircle(
        here,
        5,
        Paint()
          ..color = AppColors.primary
          ..style = PaintingStyle.stroke
          ..strokeWidth = 2.5,
      );
  }

  @override
  bool shouldRepaint(_LinePainter old) => old.line != line || old.at != at || old.isLooking != isLooking;
}
