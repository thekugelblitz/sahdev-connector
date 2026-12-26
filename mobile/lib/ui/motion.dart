import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

/// How the app moves, in one place: quick to answer a tap, soft at the end. Flutter shortens route, menu and sheet
/// motion by itself when the phone asks for less motion; the widgets here skip theirs.
abstract final class SdMotion {
  static const curve = Curves.easeOutCubic;
  static const quick = Duration(milliseconds: 180);
  static const normal = Duration(milliseconds: 220);

  static const _menu = AnimationStyle(duration: Duration(milliseconds: 170), reverseDuration: Duration(milliseconds: 110), curve: curve);
  static const _dialog = AnimationStyle(duration: Duration(milliseconds: 200), reverseDuration: Duration(milliseconds: 120), curve: curve);

  static Duration of(BuildContext context, Duration d) => (MediaQuery.maybeDisableAnimationsOf(context) ?? false) ? Duration.zero : d;
}

/// Android's page change (the new page slides in and fades), in 300 ms instead of 450.
class SdPageTransitionsBuilder extends FadeForwardsPageTransitionsBuilder {
  const SdPageTransitionsBuilder();

  @override
  Duration get transitionDuration => const Duration(milliseconds: 300);

  @override
  Duration get reverseTransitionDuration => const Duration(milliseconds: 240);
}

void _tick() => HapticFeedback.selectionClick();

/// Every three-dot and choice menu: opens in 170 ms (Flutter's takes 300, at an even pace) with a light tick.
class SdMenuButton<T> extends PopupMenuButton<T> {
  const SdMenuButton({
    super.key,
    required super.itemBuilder,
    super.initialValue,
    super.onSelected,
    super.tooltip,
    super.enabled,
    super.icon,
    super.padding,
    super.position,
    super.constraints,
    super.child,
  }) : super(onOpened: _tick, popUpAnimationStyle: SdMotion._menu);
}

/// A dialog that fades in and settles from a slightly smaller size.
Future<T?> showSdDialog<T>(BuildContext context, {required WidgetBuilder builder}) => showDialog<T>(
      context: context,
      animationStyle: SdMotion._dialog,
      builder: (ctx) => ScaleTransition(
        scale: ModalRoute.of(ctx)!.animation!.drive(Tween(begin: 0.94, end: 1.0).chain(CurveTween(curve: SdMotion.curve))),
        child: Builder(builder: builder),
      ),
    );

/// Fades in and rises 10 px the first time it appears. Shows at once while the page itself is still sliding in or a
/// list is being scrolled (a second motion on top of those only makes the app feel slow), and for less motion.
class SdEnter extends StatefulWidget {
  final Widget child;
  const SdEnter({super.key, required this.child});

  @override
  State<SdEnter> createState() => _SdEnterState();
}

class _SdEnterState extends State<SdEnter> {
  bool? _still;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final route = ModalRoute.of(context);
    // offstage: the first frame of a page change, when Flutter only measures the new page.
    _still ??= (MediaQuery.maybeDisableAnimationsOf(context) ?? false) ||
        (route != null && (route.offstage || route.animation?.status == AnimationStatus.forward)) ||
        (Scrollable.maybeOf(context)?.position.isScrollingNotifier.value ?? false);
  }

  @override
  Widget build(BuildContext context) {
    if (_still!) return widget.child;
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 0, end: 1),
      duration: SdMotion.normal,
      curve: SdMotion.curve,
      child: widget.child,
      builder: (_, t, child) => Opacity(
        opacity: t,
        child: Transform.translate(offset: Offset(0, (1 - t) * 10), child: child),
      ),
    );
  }
}

/// Makes room for [child] smoothly and closes the gap when it is null, instead of a jump.
class SdReveal extends StatelessWidget {
  final Widget? child;
  const SdReveal({super.key, required this.child});

  @override
  Widget build(BuildContext context) {
    final box = child ?? const SizedBox(width: double.infinity);
    // No zero-length AnimatedSize for less motion: it changes itself while it is being laid out.
    if (MediaQuery.maybeDisableAnimationsOf(context) ?? false) return box;
    return AnimatedSize(duration: SdMotion.quick, curve: SdMotion.curve, alignment: Alignment.topCenter, child: box);
  }
}

/// Gives a little under the finger. For things to tap that have no ripple of their own: the orb, a picture.
class SdPress extends StatefulWidget {
  final VoidCallback? onTap;
  final Widget child;
  const SdPress({super.key, required this.onTap, required this.child});

  @override
  State<SdPress> createState() => _SdPressState();
}

class _SdPressState extends State<SdPress> {
  bool _down = false;

  void _set(bool v) => setState(() => _down = v);

  @override
  Widget build(BuildContext context) => GestureDetector(
        behavior: HitTestBehavior.opaque,
        onTap: widget.onTap,
        onTapDown: (_) => _set(true),
        onTapUp: (_) => _set(false),
        onTapCancel: () => _set(false),
        child: AnimatedScale(
          scale: _down ? 0.94 : 1,
          duration: SdMotion.of(context, const Duration(milliseconds: 120)),
          curve: SdMotion.curve,
          child: widget.child,
        ),
      );
}
