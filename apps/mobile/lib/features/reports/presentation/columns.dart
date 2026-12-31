import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';

/// One column of a picture: how far it goes [above] and [below] the line, both zero or more, in the same currency.
typedef ColumnMark = ({String label, int above, int below});

/// Columns over time, above and below one line, drawn to one scale. Time runs from left to right in both languages. It
/// carries no number: the list under it has them all, and [description] says so to a screen reader. More columns than fit
/// can be pushed aside, starting from the latest.
class ColumnsPicture extends StatelessWidget {
  const ColumnsPicture({
    super.key,
    required this.marks,
    required this.description,
    this.aboveColor = AppColors.primary,
    this.belowColor = AppColors.primary,
  });

  final List<ColumnMark> marks;
  final String description;
  final Color aboveColor;
  final Color belowColor;

  static const double _height = 150;

  /// The narrowest column with its gap.
  static const double _least = 4;

  @override
  Widget build(BuildContext context) {
    final scaler = MediaQuery.textScalerOf(context).clamp(maxScaleFactor: 1.5);
    final painter = _ColumnsPainter(
      marks: marks,
      aboveColor: aboveColor,
      belowColor: belowColor,
      scaler: scaler,
      language: context.strings.languageCode == 'ar' ? TextDirection.rtl : TextDirection.ltr,
    );
    final size = Size.fromHeight(_height + scaler.scale(AppText.navLabel.fontSize!) * 1.5 + AppSpacing.sm);
    return Semantics(
      container: true,
      image: true,
      label: description,
      excludeSemantics: true,
      child: Directionality(
        textDirection: TextDirection.ltr,
        child: LayoutBuilder(
          builder: (context, constraints) {
            final needed = marks.length * _least;
            if (needed <= constraints.maxWidth) {
              return CustomPaint(size: Size(constraints.maxWidth, size.height), painter: painter);
            }
            return SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              reverse: true,
              child: CustomPaint(size: Size(marks.length * (_least + 2), size.height), painter: painter),
            );
          },
        ),
      ),
    );
  }
}

class _ColumnsPainter extends CustomPainter {
  const _ColumnsPainter({
    required this.marks,
    required this.aboveColor,
    required this.belowColor,
    required this.scaler,
    required this.language,
  });

  final List<ColumnMark> marks;
  final Color aboveColor;
  final Color belowColor;
  final TextScaler scaler;

  /// The direction of the labels. The columns always run from left to right.
  final TextDirection language;

  @override
  void paint(Canvas canvas, Size size) {
    if (marks.isEmpty) return;
    const plot = ColumnsPicture._height;
    final highest = marks.fold(0, (most, mark) => math.max(most, mark.above));
    final lowest = marks.fold(0, (most, mark) => math.max(most, mark.below));
    final both = highest + lowest;
    // Only how high something is drawn is not a whole number.
    final line = both == 0 ? plot - 1 : (plot * (highest / both)).clamp(1.0, plot - 1);
    final slot = size.width / marks.length;
    final width = math.min(24.0, slot - (slot >= 8 ? 2 : 1));

    void column(double x, int value, double room, int most, Color color, {required bool isAbove}) {
      if (value == 0) return;
      final height = math.max(2.0, room * (value / most));
      final radius = Radius.circular(math.min(4, math.min(width / 2, height)));
      final box = isAbove ? Rect.fromLTWH(x, line - height, width, height) : Rect.fromLTWH(x, line, width, height);
      canvas.drawRRect(
        isAbove
            ? RRect.fromRectAndCorners(box, topLeft: radius, topRight: radius)
            : RRect.fromRectAndCorners(box, bottomLeft: radius, bottomRight: radius),
        Paint()..color = color,
      );
    }

    for (final (index, mark) in marks.indexed) {
      final x = index * slot + (slot - width) / 2;
      column(x, mark.above, line, highest, aboveColor, isAbove: true);
      column(x, mark.below, plot - line, lowest, belowColor, isAbove: false);
    }
    canvas.drawRect(Rect.fromLTWH(0, line - 0.5, size.width, 1), Paint()..color = AppColors.muted);
    _labels(canvas, size, slot);
  }

  /// As many names as fit beside each other, always with the latest.
  void _labels(Canvas canvas, Size size, double slot) {
    final names = [
      for (final mark in marks)
        TextPainter(
          text: TextSpan(text: mark.label, style: AppText.navLabel),
          textDirection: language,
          textScaler: scaler,
          maxLines: 1,
        )..layout(),
    ];
    final widest = names.fold(0.0, (most, name) => math.max(most, name.width));
    // The latest is moved inwards when it is wider than its column, and needs that much more room before it.
    final moved = math.max(0.0, (widest - slot) / 2);
    final step = math.max(1, ((widest + moved + AppSpacing.sm) / slot).ceil());
    var free = double.infinity;
    for (var i = names.length - 1; i >= 0; i -= step) {
      final width = names[i].width;
      final x = (i * slot + (slot - width) / 2).clamp(0.0, math.max(0.0, size.width - width)).toDouble();
      // The first may be moved inwards too, and touch the one after it.
      if (x + width > free) continue;
      names[i].paint(canvas, Offset(x, ColumnsPicture._height + AppSpacing.sm));
      free = x - AppSpacing.sm;
    }
    for (final name in names) {
      name.dispose();
    }
  }

  @override
  bool shouldRepaint(_ColumnsPainter old) =>
      old.marks != marks ||
      old.aboveColor != aboveColor ||
      old.belowColor != belowColor ||
      old.scaler != scaler ||
      old.language != language;
}

/// How much of the whole something is, as a bar that starts where the reading starts. The number stands beside it.
class ShareBar extends StatelessWidget {
  const ShareBar({super.key, required this.share});

  /// Hundredths of a percent.
  final int share;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: Container(
      height: 8,
      alignment: AlignmentDirectional.centerStart,
      decoration: BoxDecoration(color: AppColors.line, borderRadius: BorderRadius.circular(AppRadius.pill)),
      child: LayoutBuilder(
        builder: (context, constraints) => Container(
          width: share <= 0 ? 0 : math.max(4, constraints.maxWidth * share.clamp(0, 10000) / 10000),
          decoration: BoxDecoration(color: AppColors.primary, borderRadius: BorderRadius.circular(AppRadius.pill)),
        ),
      ),
    ),
  );
}

/// Names a colour of the picture.
class ColourKey extends StatelessWidget {
  const ColourKey({super.key, required this.color, required this.label});

  final Color color;
  final String label;

  @override
  Widget build(BuildContext context) => Row(
    children: [
      Container(
        width: 12,
        height: 12,
        decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(4)),
      ),
      const SizedBox(width: AppSpacing.sm),
      Flexible(child: Text(label, style: AppText.caption)),
    ],
  );
}
