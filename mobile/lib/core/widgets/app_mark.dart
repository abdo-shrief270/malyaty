import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';

/// The logo mark (design system §9): the letter م drawn as a coin with a tail, white on a `primary` tile. Two
/// strokes on a 100 unit grid, stroke 14, round caps and joins. The name beside it is never artwork: it is the
/// `app.name` string.
class AppMark extends StatelessWidget {
  const AppMark({super.key, this.size = 56});

  final double size;

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: Container(
        width: size,
        height: size,
        decoration: BoxDecoration(color: AppColors.primary, borderRadius: BorderRadius.circular(size * 0.28)),
        child: CustomPaint(painter: _MarkPainter()),
      ),
    );
  }
}

class _MarkPainter extends CustomPainter {
  @override
  void paint(Canvas canvas, Size size) {
    // The mark fills 54% of the tile's height, as in the app icon.
    final scale = size.height * 0.54 / 100;
    canvas
      ..translate((size.width - 100 * scale) / 2, (size.height - 100 * scale) / 2)
      ..scale(scale);
    final paint = Paint()
      ..color = AppColors.onPrimary
      ..style = PaintingStyle.stroke
      ..strokeWidth = 14
      ..strokeCap = StrokeCap.round
      ..strokeJoin = StrokeJoin.round;
    canvas
      ..drawCircle(const Offset(63, 36), 20, paint)
      ..drawPath(
        Path()
          ..moveTo(63, 56)
          ..lineTo(22, 56)
          ..lineTo(22, 90),
        paint,
      );
  }

  @override
  bool shouldRepaint(_MarkPainter oldDelegate) => false;
}
