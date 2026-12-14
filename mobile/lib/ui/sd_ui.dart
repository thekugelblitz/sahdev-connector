import 'dart:convert';
import 'dart:math' as math;
import 'dart:ui' show ImageFilter;

import 'package:crypto/crypto.dart';
import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../config/accents.dart';
import '../config/theme_config.dart';
import '../providers/theme_provider.dart';

/// Shared building blocks for every screen. Screens use these instead of
/// hand-styling containers, so the whole app keeps one look.

extension SdContext on BuildContext {
  SdColors get sd => Theme.of(this).extension<SdColors>()!;
  TextTheme get tt => Theme.of(this).textTheme;
  bool get reduceMotion => MediaQuery.maybeDisableAnimationsOf(this) ?? false;
}

class SdText {
  /// Geist Mono for machine text only: IDs, domains, paths, timestamps, amounts.
  static TextStyle mono(BuildContext context, {double size = 12, Color? color, FontWeight weight = FontWeight.w400}) {
    return TextStyle(
      fontFamily: ThemeConfig.monoFamily,
      fontFamilyFallback: const ['monospace'],
      fontSize: size,
      fontWeight: weight,
      letterSpacing: -0.01 * size,
      height: 1.4,
      color: color ?? context.sd.mute,
      fontFeatures: const [FontFeature.tabularFigures()],
    );
  }

  static const tabular = [FontFeature.tabularFigures()];
}

enum SdTone { ok, warn, bad, brand, neutral }

class SdToneColors {
  final Color bg, fg, dot;
  final Color? border;
  const SdToneColors(this.bg, this.fg, this.dot, [this.border]);

  static SdToneColors of(BuildContext context, SdTone tone) {
    final c = context.sd;
    switch (tone) {
      case SdTone.ok:
        return SdToneColors(c.okSoft, c.ok, c.ok);
      case SdTone.warn:
        return SdToneColors(c.warnSoft, c.warn, c.warn);
      case SdTone.bad:
        return SdToneColors(c.badSoft, c.bad, c.bad);
      case SdTone.brand:
        return SdToneColors(c.peach, c.rust, c.brand);
      case SdTone.neutral:
        return SdToneColors(Colors.transparent, c.mute, c.mute, c.line2);
    }
  }
}

/// Status pill: soft tint, 6px dot, 12px medium text. Status is green, amber or red;
/// orange (brand) only marks AI and live states.
class SdPill extends StatelessWidget {
  final String label;
  final SdTone tone;
  final bool dot;
  final bool large;

  /// A colour set elsewhere (a WHMCS ticket status colour): its soft tint and dot, theme text.
  final Color? color;

  const SdPill(this.label, {super.key, this.tone = SdTone.neutral, this.dot = true, this.large = false, this.color});

  @override
  Widget build(BuildContext context) {
    final own = color;
    var t = SdToneColors.of(context, tone);
    if (own != null) {
      final c = context.sd;
      // A colour too close to the page (WHMCS's black "Answered" on the dark theme) leans to the text colour.
      final dotColor = (own.computeLuminance() - c.surface.computeLuminance()).abs() < 0.12 ? Color.lerp(own, c.fg, 0.6)! : own;
      t = SdToneColors(dotColor.withValues(alpha: 0.13), c.fg, dotColor);
    }
    return Container(
      height: large ? 26 : 22,
      padding: EdgeInsets.symmetric(horizontal: large ? 10 : 9),
      decoration: BoxDecoration(
        color: t.bg,
        borderRadius: BorderRadius.circular(999),
        border: t.border != null ? Border.all(color: t.border!) : null,
      ),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        if (dot) ...[
          Container(width: 6, height: 6, decoration: BoxDecoration(color: t.dot, shape: BoxShape.circle)),
          const SizedBox(width: 6),
        ],
        Text(label, style: context.tt.labelSmall!.copyWith(color: t.fg, fontWeight: large ? FontWeight.w600 : FontWeight.w500)),
      ]),
    );
  }
}

/// White panel with a 1px warm hairline and 18px corners. Optional header row
/// (title, muted meta, trailing action) over a hairline. Children are separated by hairlines.
/// Fades in and rises 10 px the first time it appears. Nothing when the phone asks for less motion.
class SdEnter extends StatelessWidget {
  final Widget child;
  const SdEnter({super.key, required this.child});

  @override
  Widget build(BuildContext context) {
    if (context.reduceMotion) return child;
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 0, end: 1),
      duration: const Duration(milliseconds: 320),
      curve: Curves.easeOutCubic,
      child: child,
      builder: (_, t, child) => Opacity(
        opacity: t,
        child: Transform.translate(offset: Offset(0, (1 - t) * 10), child: child),
      ),
    );
  }
}

class SdPanel extends StatelessWidget {
  final String? title;
  final String? meta;
  final Widget? trailing;
  final List<Widget> children;
  final EdgeInsetsGeometry? padding;
  final bool divided;
  final Color? color;

  const SdPanel({
    super.key,
    this.title,
    this.meta,
    this.trailing,
    required this.children,
    this.padding,
    this.divided = true,
    this.color,
  });

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final body = <Widget>[];
    for (var i = 0; i < children.length; i++) {
      if (i > 0 && divided) body.add(Divider(height: 1, thickness: 1, color: c.line));
      body.add(children[i]);
    }
    return SdEnter(child: Container(
      decoration: BoxDecoration(
        color: color ?? c.surface,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: c.line),
      ),
      clipBehavior: Clip.antiAlias,
      child: Material(
        type: MaterialType.transparency,
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
          if (title != null)
            Container(
              padding: const EdgeInsets.fromLTRB(16, 12, 8, 10),
              constraints: const BoxConstraints(minHeight: 48),
              decoration: BoxDecoration(border: Border(bottom: BorderSide(color: c.line))),
              child: Row(children: [
                Expanded(child: Text(title!, style: context.tt.titleSmall)),
                if (meta != null)
                  Padding(
                    padding: const EdgeInsets.only(right: 8),
                    child: Text(meta!, style: SdText.mono(context)),
                  ),
                if (trailing != null) trailing!,
                if (trailing == null) const SizedBox(width: 8),
              ]),
            ),
          if (padding != null)
            Padding(padding: padding!, child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: body))
          else
            ...body,
        ]),
      ),
    ));
  }
}

/// A tappable row inside an [SdPanel].
class SdRow extends StatelessWidget {
  final Widget child;
  final VoidCallback? onTap;
  final VoidCallback? onLongPress;
  final EdgeInsetsGeometry padding;

  const SdRow({super.key, required this.child, this.onTap, this.onLongPress, this.padding = const EdgeInsets.fromLTRB(16, 14, 16, 14)});

  @override
  Widget build(BuildContext context) {
    return InkWell(
      onTap: onTap,
      onLongPress: onLongPress,
      highlightColor: context.sd.sand,
      splashColor: context.sd.sand,
      child: Padding(padding: padding, child: child),
    );
  }
}

/// Key and value line for detail panels. Values that are machine text use mono.
class SdKV extends StatelessWidget {
  final String label;
  final String value;
  final bool mono;
  final Color? valueColor;
  final VoidCallback? onCopy;

  const SdKV(this.label, this.value, {super.key, this.mono = false, this.valueColor, this.onCopy});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final v = Text(
      value.isEmpty ? '—' : value,
      textAlign: TextAlign.right,
      style: mono
          ? SdText.mono(context, size: 13, color: valueColor ?? c.fg)
          : context.tt.bodyMedium!.copyWith(color: valueColor ?? c.fg, fontWeight: FontWeight.w500),
    );
    return InkWell(
      onLongPress: onCopy ??
          (value.isEmpty
              ? null
              : () {
                  Clipboard.setData(ClipboardData(text: value));
                  showSdSnack(context, '$label copied');
                }),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(label, style: context.tt.bodyMedium!.copyWith(color: c.mute)),
          const SizedBox(width: 16),
          Expanded(child: v),
        ]),
      ),
    );
  }
}

/// Round avatar: the person's Gravatar when [email] has one, their initials otherwise
/// (and while the picture loads, or when offline).
class SdAvatar extends StatelessWidget {
  final String name;
  final String? email;
  final double size;
  final bool ink;
  final bool anonymous;

  const SdAvatar(this.name, {super.key, this.email, this.size = 40, this.ink = false, this.anonymous = false});

  /// Gravatar hashes that answered "no picture" this session, so lists do not ask again.
  static final Set<String> _noGravatar = {};

  /// Gravatar's hash of an email (SHA-256 of the trimmed, lower-cased address), or null.
  static String? gravatarHash(String? email) {
    final e = (email ?? '').trim().toLowerCase();
    if (!RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(e)) return null;
    return sha256.convert(utf8.encode(e)).toString();
  }

  static String initials(String name) {
    final parts = name.trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty && RegExp(r'[A-Za-z0-9]').hasMatch(p)).toList();
    if (parts.isEmpty) return '?';
    if (parts.length == 1) return parts.first.substring(0, math.min(2, parts.first.length)).toUpperCase();
    return (parts.first[0] + parts.last[0]).toUpperCase();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final bg = ink ? c.ink : (anonymous ? c.sand : c.peach);
    final fg = ink ? c.cream : (anonymous ? c.mute : c.rust);
    final base = Container(
      width: size,
      height: size,
      alignment: Alignment.center,
      decoration: BoxDecoration(color: bg, shape: BoxShape.circle, border: anonymous ? Border.all(color: c.line) : null),
      child: anonymous
          ? Icon(Icons.person_outline_rounded, size: size * 0.5, color: fg)
          : Text(initials(name), style: TextStyle(fontSize: size * 0.34, fontWeight: FontWeight.w600, color: fg, letterSpacing: 0.2)),
    );
    final hash = anonymous ? null : gravatarHash(email);
    if (hash == null || _noGravatar.contains(hash)) return base;
    final px = (size * MediaQuery.devicePixelRatioOf(context)).round().clamp(32, 512);
    return SizedBox(
      width: size,
      height: size,
      child: Stack(fit: StackFit.expand, children: [
        base,
        ClipOval(
          child: Image.network(
            // d=404: no picture means an error, so the initials stay instead of a stock image.
            'https://www.gravatar.com/avatar/$hash?s=$px&d=404',
            fit: BoxFit.cover,
            gaplessPlayback: true,
            frameBuilder: (_, child, frame, sync) => sync || frame != null ? child : const SizedBox.shrink(),
            errorBuilder: (context, error, stack) {
              _noGravatar.add(hash);
              return const SizedBox.shrink();
            },
          ),
        ),
      ]),
    );
  }
}

class SdStat {
  final String value;
  final String label;
  final Color? valueColor;
  final bool selected;
  final VoidCallback? onTap;
  const SdStat(this.value, this.label, {this.valueColor, this.selected = false, this.onTap});
}

/// One bordered strip split into cells. Cells with [SdStat.onTap] act as filter tabs.
class SdStatStrip extends StatelessWidget {
  final List<SdStat> items;
  const SdStatStrip(this.items, {super.key});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Container(
      decoration: BoxDecoration(
        color: c.line,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: c.line),
      ),
      clipBehavior: Clip.antiAlias,
      child: IntrinsicHeight(
        child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          for (var i = 0; i < items.length; i++) ...[
            if (i > 0) const SizedBox(width: 1),
            Expanded(child: _cell(context, items[i])),
          ],
        ]),
      ),
    );
  }

  Widget _cell(BuildContext context, SdStat s) {
    final c = context.sd;
    final content = Padding(
      padding: const EdgeInsets.fromLTRB(12, 10, 8, 10),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
        Text(s.value,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: context.tt.titleLarge!.copyWith(
              fontSize: 19,
              color: s.valueColor ?? c.fg,
              fontFeatures: SdText.tabular,
            )),
        const SizedBox(height: 2),
        Text(s.label,
            maxLines: 2,
            style: context.tt.labelSmall!.copyWith(
              color: s.selected ? c.fg : c.mute,
              fontWeight: s.selected ? FontWeight.w600 : FontWeight.w400,
            )),
      ]),
    );
    final bg = s.selected ? c.sand : c.surface;
    if (s.onTap == null) return ColoredBox(color: bg, child: content);
    return Semantics(
      selected: s.selected,
      button: true,
      child: Material(
        color: bg,
        child: InkWell(
          onTap: () {
            HapticFeedback.selectionClick();
            s.onTap!();
          },
          child: ConstrainedBox(constraints: const BoxConstraints(minHeight: 64), child: content),
        ),
      ),
    );
  }
}

class SdFilter {
  final String label;
  final int? count;
  final bool selected;
  final VoidCallback onTap;
  const SdFilter(this.label, {this.count, required this.selected, required this.onTap});
}

/// Horizontally scrolling filter chips. Selected = peach with rust text.
class SdFilterBar extends StatelessWidget {
  final List<SdFilter> filters;
  final EdgeInsetsGeometry padding;
  const SdFilterBar(this.filters, {super.key, this.padding = const EdgeInsets.fromLTRB(16, 4, 16, 12)});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    // Align keeps the chips at the start even when they all fit on screen.
    return Align(
      alignment: AlignmentDirectional.centerStart,
      child: SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        padding: padding,
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          for (final f in filters)
            Padding(
              padding: const EdgeInsets.only(right: 8),
              child: Semantics(
                selected: f.selected,
                button: true,
                // The chosen chip slides its colour in rather than snapping.
                child: AnimatedContainer(
                  duration: const Duration(milliseconds: 220),
                  curve: Curves.easeOutCubic,
                  decoration: BoxDecoration(
                    color: f.selected ? c.peach : c.surface,
                    borderRadius: BorderRadius.circular(9),
                    border: Border.all(color: f.selected ? Colors.transparent : c.line2),
                  ),
                  child: Material(
                  type: MaterialType.transparency,
                  child: InkWell(
                    borderRadius: BorderRadius.circular(9),
                    onTap: () {
                      HapticFeedback.selectionClick();
                      f.onTap();
                    },
                    child: Container(
                      height: 36,
                      padding: const EdgeInsets.symmetric(horizontal: 12),
                      alignment: Alignment.center,
                      child: Row(mainAxisSize: MainAxisSize.min, children: [
                        Text(f.label, style: context.tt.labelMedium!.copyWith(color: f.selected ? c.rust : c.fg)),
                        if (f.count != null) ...[
                          const SizedBox(width: 6),
                          Text('${f.count}',
                              style: context.tt.labelMedium!.copyWith(
                                color: f.selected ? c.rust : c.mute,
                                fontWeight: FontWeight.w500,
                                fontFeatures: SdText.tabular,
                              )),
                        ],
                      ]),
                    ),
                  ),
                ),
                ),
              ),
            ),
        ]),
      ),
    );
  }
}

class SdSearchField extends StatelessWidget {
  final TextEditingController controller;
  final String hint;
  final ValueChanged<String>? onChanged;
  final ValueChanged<String>? onSubmitted;
  final bool autofocus;

  const SdSearchField({super.key, required this.controller, required this.hint, this.onChanged, this.onSubmitted, this.autofocus = false});

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<TextEditingValue>(
      valueListenable: controller,
      builder: (context, value, _) => TextField(
        controller: controller,
        autofocus: autofocus,
        onChanged: onChanged,
        onSubmitted: onSubmitted,
        textInputAction: TextInputAction.search,
        style: context.tt.bodyLarge,
        decoration: InputDecoration(
          hintText: hint,
          prefixIcon: const Icon(Icons.search_rounded, size: 20),
          suffixIcon: value.text.isEmpty
              ? null
              : IconButton(
                  tooltip: 'Clear search',
                  icon: const Icon(Icons.close_rounded, size: 20),
                  onPressed: () {
                    controller.clear();
                    onChanged?.call('');
                    onSubmitted?.call('');
                  },
                ),
          contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
        ),
      ),
    );
  }
}

/// Empty, error and first-load states share one calm layout.
class SdMessage extends StatelessWidget {
  final IconData icon;
  final String title;
  final String? message;
  final String? actionLabel;
  final VoidCallback? onAction;
  final bool error;

  const SdMessage({super.key, required this.icon, required this.title, this.message, this.actionLabel, this.onAction, this.error = false});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SdEnter(child: Center(
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 32, vertical: 40),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          // A soft halo around the icon.
          Container(
            width: 84,
            height: 84,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              gradient: RadialGradient(colors: [(error ? c.badSoft : c.peach), (error ? c.badSoft : c.peach).withValues(alpha: 0)]),
            ),
            child: Container(
              width: 56,
              height: 56,
              decoration: BoxDecoration(color: error ? c.badSoft : c.sand, shape: BoxShape.circle, border: Border.all(color: c.line)),
              child: Icon(icon, color: error ? c.bad : c.rust, size: 26),
            ),
          ),
          const SizedBox(height: 16),
          Text(title, textAlign: TextAlign.center, style: context.tt.titleMedium),
          if (message != null) ...[
            const SizedBox(height: 6),
            Text(message!, textAlign: TextAlign.center, style: context.tt.bodyMedium!.copyWith(color: c.mute)),
          ],
          if (actionLabel != null && onAction != null) ...[
            const SizedBox(height: 20),
            OutlinedButton(onPressed: onAction, child: Text(actionLabel!)),
          ],
        ]),
      ),
    ));
  }
}

/// Placeholder rows while a list loads for the first time.
class SdLoadingList extends StatefulWidget {
  final int rows;
  final EdgeInsetsGeometry padding;
  const SdLoadingList({super.key, this.rows = 6, this.padding = const EdgeInsets.fromLTRB(16, 0, 16, 16)});

  @override
  State<SdLoadingList> createState() => _SdLoadingListState();
}

class _SdLoadingListState extends State<SdLoadingList> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 1100));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (context.reduceMotion) {
      _c.stop();
      _c.value = 0.5;
    } else if (!_c.isAnimating) {
      _c.repeat(reverse: true);
    }
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    Widget bar(double w, double h) => Container(
          width: w,
          height: h,
          decoration: BoxDecoration(color: c.sand, borderRadius: BorderRadius.circular(4)),
        );
    return Semantics(
      label: 'Loading',
      child: Padding(
        padding: widget.padding.add(EdgeInsets.only(top: MediaQuery.paddingOf(context).top)), // under a glass top
        child: FadeTransition(
          opacity: Tween(begin: 0.55, end: 1.0).animate(_c),
          child: SdPanel(children: [
            for (var i = 0; i < widget.rows; i++)
              Padding(
                padding: const EdgeInsets.all(16),
                child: Row(children: [
                  Container(width: 40, height: 40, decoration: BoxDecoration(color: c.sand, shape: BoxShape.circle)),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      bar(140.0 + (i % 3) * 30, 12),
                      const SizedBox(height: 8),
                      bar(90, 10),
                      const SizedBox(height: 8),
                      bar(200.0 - (i % 2) * 40, 10),
                    ]),
                  ),
                ]),
              ),
          ]),
        ),
      ),
    );
  }
}

/// Sahdev constellation mark: five stars joined into an S, the middle one orange.
class SdMark extends StatelessWidget {
  final double size;
  final Color? color;
  const SdMark({super.key, this.size = 28, this.color});

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: CustomPaint(size: Size.square(size), painter: _MarkPainter(color ?? context.sd.fg, context.sd.brand)),
    );
  }
}

class _MarkPainter extends CustomPainter {
  final Color color;
  final Color accent;
  _MarkPainter(this.color, this.accent);

  // The brand symbol (sahdev-cloud/brand/final/sahdev-symbol.svg), drawn on a 64-unit grid.
  static final Path _stars = Path()
    ..moveTo(33.42, 30.25)
    ..relativeLineTo(11.68, 9.49)
    ..relativeCubicTo(0.86, -0.48, 1.85, -0.75, 2.9, -0.75)
    ..relativeCubicTo(3.31, 0, 6, 2.69, 6, 6)
    ..relativeCubicTo(0, 3.31, -2.69, 6, -6, 6)
    ..relativeCubicTo(-2.08, 0, -3.92, -1.06, -4.99, -2.67)
    ..relativeLineTo(-23.1, 4.76)
    ..relativeCubicTo(-0.51, 2.8, -2.96, 4.92, -5.9, 4.92)
    ..relativeCubicTo(-3.31, 0, -6, -2.69, -6, -6)
    ..relativeCubicTo(0, -3.31, 2.69, -6, 6, -6)
    ..relativeCubicTo(2.08, 0, 3.92, 1.06, 4.99, 2.67)
    ..relativeLineTo(23.1, -4.76)
    ..relativeCubicTo(0.04, -0.23, 0.1, -0.46, 0.17, -0.68)
    ..relativeLineTo(-23.36, -18.98)
    ..relativeCubicTo(-0.86, 0.48, -1.85, 0.75, -2.9, 0.75)
    ..relativeCubicTo(-3.31, 0, -6, -2.69, -6, -6)
    ..relativeCubicTo(0, -3.31, 2.69, -6, 6, -6)
    ..relativeCubicTo(2.08, 0, 3.92, 1.06, 4.99, 2.67)
    ..relativeLineTo(23.1, -4.76)
    ..relativeCubicTo(0.51, -2.8, 2.96, -4.92, 5.9, -4.92)
    ..relativeCubicTo(3.31, 0, 6, 2.69, 6, 6)
    ..relativeCubicTo(0, 3.31, -2.69, 6, -6, 6)
    ..relativeCubicTo(-2.08, 0, -3.92, -1.06, -4.99, -2.67)
    ..relativeLineTo(-23.1, 4.76)
    ..relativeCubicTo(-0.04, 0.23, -0.1, 0.46, -0.17, 0.68)
    ..close();

  @override
  void paint(Canvas canvas, Size size) {
    canvas.save();
    canvas.scale(size.width / 64);
    canvas.drawPath(_stars, Paint()..color = color);
    canvas.drawCircle(const Offset(32, 32), 8, Paint()..color = accent);
    canvas.restore();
  }

  @override
  bool shouldRepaint(_MarkPainter old) => old.color != color || old.accent != accent;
}

/// An accent's colours as small overlapping dots: one for a single colour, up to five for a set.
/// Decorative: the accent's name is always said next to it.
class SdAccentDots extends StatelessWidget {
  final SdAccent accent;
  final double size;
  const SdAccentDots(this.accent, {super.key, this.size = 16});

  @override
  Widget build(BuildContext context) {
    final ring = context.sd.surface;
    final colors = accent.colors;
    final step = size * 0.62;
    return ExcludeSemantics(
      child: SizedBox(
        width: size + step * (colors.length - 1),
        height: size,
        child: Stack(children: [
          // The first colour is drawn last, so it sits on top.
          for (var i = colors.length - 1; i >= 0; i--)
            Positioned(
              left: step * i,
              child: Container(
                width: size,
                height: size,
                decoration: BoxDecoration(color: colors[i], shape: BoxShape.circle, border: Border.all(color: ring, width: 1.5)),
              ),
            ),
        ]),
      ),
    );
  }
}

/// Dark "ink island" used for AI drafts and urgent banners. Stays dark in both themes.
class SdInk extends StatelessWidget {
  final Widget child;
  final EdgeInsetsGeometry padding;
  final double radius;
  const SdInk({super.key, required this.child, this.padding = const EdgeInsets.all(14), this.radius = 18});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Container(
      padding: padding,
      decoration: BoxDecoration(
        color: c.ink,
        borderRadius: BorderRadius.circular(radius),
        border: Border.all(color: c.ink3),
      ),
      child: DefaultTextStyle.merge(style: TextStyle(color: c.cream), child: child),
    );
  }
}

/// Small section heading between panels.
class SdSectionTitle extends StatelessWidget {
  final String text;
  final Widget? trailing;
  const SdSectionTitle(this.text, {super.key, this.trailing});

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(4, 24, 0, 10),
      child: Row(children: [
        Expanded(child: Text(text, style: context.tt.titleSmall)),
        if (trailing != null) trailing!,
      ]),
    );
  }
}

/// Top-level app bar: title, optional actions, and the account avatar.
PreferredSizeWidget sdHomeAppBar(BuildContext context, {required String title, List<Widget> actions = const [], Widget? leading}) {
  return AppBar(
    toolbarHeight: 64,
    titleSpacing: leading == null ? 16 : 4,
    leading: leading,
    automaticallyImplyLeading: false,
    title: Text(title),
    actions: [...actions, const SizedBox(width: 4)],
  );
}

/// Frosted glass: blurs what lies behind and tints it with [color]. Plain [color] when it is
/// turned off in Settings, or the phone asks for less motion or more contrast.
class SdGlass extends StatelessWidget {
  final Color color;
  final Widget child;
  const SdGlass({super.key, required this.color, required this.child});

  static bool on(BuildContext context, {bool listen = true}) =>
      (Provider.of<ThemeProvider?>(context, listen: listen)?.glass ?? false) &&
      !(MediaQuery.maybeDisableAnimationsOf(context) ?? false) &&
      !(MediaQuery.maybeHighContrastOf(context) ?? false);

  @override
  Widget build(BuildContext context) {
    if (!on(context)) return ColoredBox(color: color, child: child);
    return ClipRect(
      child: BackdropFilter(
        filter: ImageFilter.blur(sigmaX: 30, sigmaY: 30),
        // A 60% tint: the content shows through, text on top stays readable.
        child: ColoredBox(color: color.withValues(alpha: 0.6), child: child),
      ),
    );
  }
}

/// A home tab. With glass on, the app bar and [header] (search, filters) are one frosted panel and
/// the list scrolls under it and under the bottom bar. [body] gets those heights as MediaQuery
/// padding: lists add `MediaQuery.paddingOf(context)` to their own padding. With glass off it is
/// the plain layout: app bar, header, then the body.
class SdTabPage extends StatefulWidget {
  final PreferredSizeWidget appBar;
  final List<Widget> header;
  final WidgetBuilder body;
  const SdTabPage({super.key, required this.appBar, this.header = const [], required this.body});

  @override
  State<SdTabPage> createState() => _SdTabPageState();
}

class _SdTabPageState extends State<SdTabPage> {
  final _top = GlobalKey();
  double? _height;

  void _measure(Duration _) {
    final h = _top.currentContext?.size?.height;
    if (mounted && h != null && h != _height) setState(() => _height = h);
  }

  @override
  Widget build(BuildContext context) {
    final mq = MediaQuery.of(context);
    final theme = Theme.of(context);
    if (!SdGlass.on(context)) {
      return Scaffold(
        appBar: widget.appBar,
        body: Column(children: [...widget.header, Expanded(child: Builder(builder: widget.body))]),
      );
    }
    if (_height == null) WidgetsBinding.instance.addPostFrameCallback(_measure);
    final top = _height ?? mq.padding.top + 64 + 60;
    return Scaffold(
      body: Stack(children: [
        MediaQuery(data: mq.copyWith(padding: mq.padding.copyWith(top: top)), child: Builder(builder: widget.body)),
        Positioned(
          top: 0,
          left: 0,
          right: 0,
          child: SdGlass(
            color: context.sd.paper,
            child: Theme(
              data: theme.copyWith(appBarTheme: theme.appBarTheme.copyWith(backgroundColor: Colors.transparent)),
              // The panel grows and shrinks smoothly (search opening, offline banner) and the list below
              // follows it frame by frame, so nothing jumps.
              child: NotificationListener<SizeChangedLayoutNotification>(
                onNotification: (_) {
                  WidgetsBinding.instance.addPostFrameCallback(_measure);
                  return true;
                },
                child: SizeChangedLayoutNotifier(
                  key: _top,
                  child: AnimatedSize(
                    duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 220),
                    curve: Curves.easeOutCubic,
                    alignment: Alignment.topCenter,
                    child: Column(mainAxisSize: MainAxisSize.min, children: [widget.appBar, ...widget.header]),
                  ),
                ),
              ),
            ),
          ),
        ),
      ]),
    );
  }
}

Future<T?> showSdSheet<T>(BuildContext context, {required WidgetBuilder builder, bool expand = false}) {
  return showModalBottomSheet<T>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    // _SdSheet draws the surface and the handle itself, so it can follow a theme change while open.
    showDragHandle: false,
    backgroundColor: Colors.transparent,
    builder: (ctx) {
      final content = _SdSheet(builder: builder);
      if (!expand) return content;
      return DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.9,
        minChildSize: 0.5,
        maxChildSize: 0.95,
        builder: (_, scroll) => PrimaryScrollController(controller: scroll, child: content),
      );
    },
  );
}

/// A sheet's surface. A modal route keeps the theme it was opened with, so a theme change made inside
/// the sheet (the account menu's Appearance) would show only after reopening. This reads the current
/// theme and fades to it. Solid, not glass: blurring the whole screen while the sheet slides up stutters.
class _SdSheet extends StatelessWidget {
  final WidgetBuilder builder;
  const _SdSheet({required this.builder});

  @override
  Widget build(BuildContext context) {
    final tp = Provider.of<ThemeProvider?>(context);
    var theme = Theme.of(context);
    if (tp != null) {
      final dark = switch (tp.themeMode) {
        ThemeMode.dark => true,
        ThemeMode.light => false,
        _ => MediaQuery.platformBrightnessOf(context) == Brightness.dark,
      };
      theme = dark ? tp.darkTheme : tp.lightTheme;
    }
    return AnimatedTheme(
      data: theme,
      duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 250),
      child: Builder(builder: (context) {
        final c = context.sd;
        // Material, not ColoredBox: list tiles in the sheet draw their ripples on it.
        return Material(
          color: c.paper,
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 22),
              child: Container(
                width: 32,
                height: 4,
                decoration: BoxDecoration(color: c.line2, borderRadius: BorderRadius.circular(2)),
              ),
            ),
            Flexible(
              child: Padding(
                padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
                child: Builder(builder: builder),
              ),
            ),
          ]),
        );
      }),
    );
  }
}

/// Confirmation for decisions that must interrupt. Returns true when confirmed.
Future<bool> showSdConfirm(
  BuildContext context, {
  required String title,
  required String message,
  required String confirmLabel,
  bool destructive = false,
  String cancelLabel = 'Cancel',
}) async {
  final c = context.sd;
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      backgroundColor: c.paper,
      surfaceTintColor: Colors.transparent,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(22), side: BorderSide(color: c.line)),
      titleTextStyle: ctx.tt.titleLarge,
      contentTextStyle: ctx.tt.bodyMedium!.copyWith(color: c.mute),
      title: Text(title),
      content: Text(message),
      actionsPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
      actions: [
        TextButton(
          style: TextButton.styleFrom(foregroundColor: c.fg),
          onPressed: () => Navigator.of(ctx).pop(false),
          child: Text(cancelLabel),
        ),
        FilledButton(
          style: destructive ? FilledButton.styleFrom(backgroundColor: c.bad, foregroundColor: c.onBad) : null,
          onPressed: () => Navigator.of(ctx).pop(true),
          child: Text(confirmLabel),
        ),
      ],
    ),
  );
  return ok == true;
}

void showSdSnack(BuildContext context, String message, {String? actionLabel, VoidCallback? onAction, bool error = false}) {
  final messenger = ScaffoldMessenger.maybeOf(context);
  if (messenger == null) return;
  messenger
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(
      content: Row(children: [
        if (error) ...[
          const Icon(Icons.error_outline_rounded, size: 18, color: Color(0xFFFF7A6B)),
          const SizedBox(width: 10),
        ],
        Expanded(child: Text(message)),
      ]),
      duration: Duration(milliseconds: actionLabel != null ? 5000 : 3200),
      action: actionLabel != null && onAction != null ? SnackBarAction(label: actionLabel, onPressed: onAction) : null,
    ));
}

/// A sort button for a list: shows [options] (key, label) in a sheet, ticks [current] and
/// calls [onChanged] with the chosen key.
class SdSortButton extends StatelessWidget {
  final List<(String, String)> options;
  final String current;
  final ValueChanged<String> onChanged;
  final String title;

  const SdSortButton({super.key, required this.options, required this.current, required this.onChanged, this.title = 'Sort'});

  @override
  Widget build(BuildContext context) {
    return IconButton(
      tooltip: title,
      icon: const Icon(Icons.sort_rounded),
      onPressed: () => showSdSheet(context, builder: (ctx) {
        return SafeArea(
          top: false,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Padding(padding: const EdgeInsets.fromLTRB(20, 0, 20, 8), child: Text(title, style: ctx.tt.titleMedium)),
            for (final (key, label) in options)
              ListTile(
                title: Text(label),
                trailing: key == current ? Icon(Icons.check_rounded, color: ctx.sd.rust) : null,
                onTap: () {
                  Navigator.of(ctx).pop();
                  if (key != current) onChanged(key);
                },
              ),
            const SizedBox(height: 8),
          ]),
        );
      }),
    );
  }
}

/// Relative time from a server timestamp ("2026-12-04 14:02:11" or ISO).
String sdAgo(String? raw) {
  if (raw == null || raw.isEmpty) return '';
  final t = DateTime.tryParse(raw.contains('T') ? raw : raw.replaceFirst(' ', 'T'));
  if (t == null) return raw;
  final d = DateTime.now().difference(t);
  if (d.isNegative || d.inSeconds < 45) return 'now';
  if (d.inMinutes < 60) return '${d.inMinutes}m';
  if (d.inHours < 24) return '${d.inHours}h';
  if (d.inDays < 7) return '${d.inDays}d';
  return '${t.day} ${const ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][t.month - 1]}';
}

/// Maps WHMCS status words to the three status tones.
SdTone sdToneForStatus(String status) {
  final s = status.toLowerCase().replaceAll('_', ' ').replaceAll('-', ' ');
  bool any(List<String> words) => words.any(s.contains);
  // Order matters: "unpaid" contains "paid".
  if (any(const ['overdue', 'terminated', 'fraud', 'failed', 'urgent'])) return SdTone.bad;
  if (any(const ['unpaid', 'suspend', 'customer reply', 'awaiting', 'pending', 'hold'])) return SdTone.warn;
  if (any(const ['paid', 'active', 'answered', 'completed', 'resolved'])) return SdTone.ok;
  return SdTone.neutral;
}
