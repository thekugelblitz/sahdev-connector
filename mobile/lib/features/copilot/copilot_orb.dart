import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';

/// Copilot's live orb, the same Siri-style orb as the web live chat widget: a turning swirl of pink, violet,
/// blue and cyan under a glassy highlight that breathes.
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
                    BoxShadow(color: const Color(0xFFEC4899).withValues(alpha: 0.35 + 0.3 * widget.level), blurRadius: widget.size * (0.4 + 0.3 * widget.level), spreadRadius: -2),
                    BoxShadow(color: const Color(0xFF8B5CF6).withValues(alpha: 0.3), blurRadius: widget.size * 0.6, offset: Offset(0, widget.size * 0.08)),
                  ],
                  gradient: SweepGradient(
                    transform: GradientRotation(v * 2 * math.pi),
                    colors: const [Color(0xFFF43F5E), Color(0xFFEC4899), Color(0xFF8B5CF6), Color(0xFF3B82F6), Color(0xFF06B6D4), Color(0xFFFB923C), Color(0xFFF43F5E)],
                  ),
                ),
                // Glassy highlight over the swirl; it drifts as the orb turns, like the web orb's glow.
                child: DecoratedBox(
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    gradient: RadialGradient(
                      center: Alignment(-0.35 + 0.2 * math.cos(v * 2 * math.pi), -0.4 + 0.15 * math.sin(v * 2 * math.pi)),
                      radius: 0.9,
                      colors: [Colors.white.withValues(alpha: 0.85), const Color(0xFFFF3366).withValues(alpha: 0.55), const Color(0xFFA855F7).withValues(alpha: 0.3), Colors.transparent],
                      stops: const [0, 0.3, 0.65, 1],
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
