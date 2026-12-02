import 'dart:math' as math;
import 'package:flutter/material.dart';

/// The Sahdev logo: five stars joined into an S (the Constellation), the middle one orange.
class SahdevLogo extends StatelessWidget {
  final double size;
  final bool withBackground;
  final double? borderRadius;
  final bool showGlow;

  const SahdevLogo({
    super.key,
    this.size = 64.0,
    this.withBackground = true,
    this.borderRadius,
    this.showGlow = true,
  });

  @override
  Widget build(BuildContext context) {
    final radius = borderRadius ?? (size * 0.22);

    Widget mark = SizedBox(
      width: size,
      height: size,
      child: CustomPaint(
        painter: _ConstellationPainter(),
      ),
    );

    if (!withBackground) {
      return mark;
    }

    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        color: const Color(0xFF141210),
        borderRadius: BorderRadius.circular(radius),
        border: Border.all(
          color: const Color(0xFF2C2824),
          width: math.max(1.0, size * 0.015),
        ),
        boxShadow: showGlow
            ? [
                BoxShadow(
                  color: const Color(0xFF141210).withOpacity(0.25),
                  blurRadius: size * 0.25,
                  offset: Offset(0, size * 0.08),
                ),
              ]
            : null,
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(radius),
        child: mark,
      ),
    );
  }
}

/// Horizontal Lockup for Headers / AppBars / Web Navbars
class SahdevHorizontalLogo extends StatelessWidget {
  final double height;
  final Color textColor;
  final String subtitle;

  const SahdevHorizontalLogo({
    super.key,
    this.height = 36.0,
    this.textColor = Colors.white,
    this.subtitle = "AI TICKET INTELLIGENCE",
  });

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.center,
      children: [
        SahdevLogo(
          size: height,
          withBackground: true,
          showGlow: false,
        ),
        SizedBox(width: height * 0.3),
        Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              "Sahdev",
              style: TextStyle(
                fontFamily: 'Inter',
                fontSize: height * 0.52,
                fontWeight: FontWeight.w600,
                color: textColor,
                letterSpacing: -0.4,
                height: 1.0,
              ),
            ),
            SizedBox(height: height * 0.08),
            Text(
              subtitle,
              style: TextStyle(
                fontFamily: 'Inter',
                fontSize: height * 0.22,
                fontWeight: FontWeight.w600,
                color: const Color(0xFFFF6C2C),
                letterSpacing: 2.0,
                height: 1.0,
              ),
            ),
          ],
        ),
      ],
    );
  }
}

class _ConstellationPainter extends CustomPainter {
  static const _stars = [
    Offset(50, 12),
    Offset(16, 19),
    Offset(32, 32),
    Offset(48, 45),
    Offset(14, 52),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    const ink = Color(0xFFFBF7F1);
    canvas.save();
    // The artwork is 64 x 64; drawn at 69% it leaves the tile a clear margin.
    canvas.translate(size.width * 0.155, size.height * 0.155);
    canvas.scale(size.width * 0.69 / 64);

    canvas.drawPath(
      Path()..addPolygon(_stars, false),
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 5
        ..strokeCap = StrokeCap.round
        ..strokeJoin = StrokeJoin.round
        ..color = ink,
    );
    for (final star in _stars) {
      canvas.drawCircle(star, 6, Paint()..color = ink);
    }
    canvas.drawCircle(_stars[2], 8, Paint()..color = const Color(0xFFFF6C2C));
    canvas.restore();
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}
