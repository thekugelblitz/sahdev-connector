import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';

/// Copilot's live orb: a slowly turning ring of brand colours around a glowing core that breathes.
/// [busy] spins it faster while Copilot is writing. Still when the phone asks for less motion.
class CopilotOrb extends StatefulWidget {
  final double size;
  final bool busy;

  /// Drawn once, without animation: for the many small orbs in lists.
  final bool still;

  /// Microphone loudness while listening, 0..1: the orb swells with the voice.
  final double level;
  const CopilotOrb({super.key, this.size = 44, this.busy = false, this.still = false, this.level = 0});

  @override
  State<CopilotOrb> createState() => _CopilotOrbState();
}

class _CopilotOrbState extends State<CopilotOrb> with SingleTickerProviderStateMixin {
  late final AnimationController _t = AnimationController(vsync: this, duration: const Duration(seconds: 6));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _run();
  }

  @override
  void didUpdateWidget(CopilotOrb old) {
    super.didUpdateWidget(old);
    if (old.busy != widget.busy) _run();
  }

  void _run() {
    if (widget.still || context.reduceMotion) {
      _t.stop();
      return;
    }
    _t.duration = Duration(milliseconds: widget.busy ? 1800 : 6000);
    _t.repeat();
  }

  @override
  void dispose() {
    _t.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return RepaintBoundary(
      child: AnimatedBuilder(
        animation: _t,
        builder: (context, _) {
          final v = _t.value;
          final breathe = 1 + 0.045 * math.sin(v * 2 * math.pi * 2);
          return AnimatedScale(
            scale: breathe + (context.reduceMotion ? 0 : 0.22 * widget.level),
            duration: const Duration(milliseconds: 90),
            child: SizedBox.square(
              dimension: widget.size,
              child: DecoratedBox(
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  boxShadow: [
                    BoxShadow(color: c.btn.withValues(alpha: 0.45), blurRadius: widget.size * 0.45, spreadRadius: -2),
                    BoxShadow(color: const Color(0xFF8B5CF6).withValues(alpha: 0.25), blurRadius: widget.size * 0.6, offset: Offset(0, widget.size * 0.08)),
                  ],
                  gradient: SweepGradient(
                    transform: GradientRotation(v * 2 * math.pi),
                    colors: [c.btn, const Color(0xFFFFB547), const Color(0xFFFF5E8A), const Color(0xFF8B5CF6), c.btn],
                  ),
                ),
                child: Padding(
                  padding: EdgeInsets.all(widget.size * 0.1),
                  child: DecoratedBox(
                    decoration: BoxDecoration(
                      shape: BoxShape.circle,
                      gradient: RadialGradient(
                        center: Alignment(-0.3 + 0.2 * math.cos(v * 2 * math.pi), -0.35 + 0.15 * math.sin(v * 2 * math.pi)),
                        radius: 0.95,
                        colors: [Colors.white.withValues(alpha: 0.95), const Color(0xFFFFD2B8), c.btn],
                        stops: const [0, 0.35, 1],
                      ),
                    ),
                  ),
                ),
              ),
            ),
          );
        },
      ),
    );
  }
}
