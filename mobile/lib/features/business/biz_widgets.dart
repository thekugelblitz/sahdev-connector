import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';

/// A bordered block on the page background.
class BizCard extends StatelessWidget {
  final String? title;
  final Widget child;
  final EdgeInsetsGeometry padding;
  final VoidCallback? onTap;
  const BizCard({super.key, this.title, required this.child, this.padding = const EdgeInsets.all(14), this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final body = Padding(
      padding: padding,
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (title != null && title!.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Semantics(header: true, child: Text(title!, style: context.tt.titleSmall!.copyWith(color: c.fg, fontWeight: FontWeight.w700))),
          ),
        child,
      ]),
    );
    return Material(
      color: c.surface,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: BorderSide(color: c.line)),
      clipBehavior: Clip.antiAlias,
      child: onTap == null ? body : InkWell(onTap: onTap, child: body),
    );
  }
}

/// A report notice: info (neutral), warn or good.
class BizNotice extends StatelessWidget {
  final String tone, text;
  const BizNotice({super.key, required this.tone, required this.text});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final (bg, fg, icon) = switch (tone) {
      'warn' => (c.warnSoft, c.warn, Icons.warning_amber_rounded),
      'good' => (c.okSoft, c.ok, Icons.check_circle_outline),
      _ => (c.sand, c.fg, Icons.info_outline),
    };
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(12)),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Icon(icon, size: 20, color: tone == 'info' || tone.isEmpty ? c.mute : fg),
        const SizedBox(width: 10),
        Expanded(child: Text(text, style: context.tt.bodyMedium!.copyWith(color: fg))),
      ]),
    );
  }
}

/// The answer for a workspace without the add-on: title, text and points. The add-on is bought in the
/// Sahdev Cloud portal; the app shows no price and no purchase.
class BizLocked extends StatelessWidget {
  final Map locked;
  const BizLocked({super.key, required this.locked});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final points = [for (final p in (locked['points'] as List? ?? const [])) '$p'];
    return BizCard(
      padding: const EdgeInsets.all(18),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Icon(Icons.lock_outline, size: 22, color: c.rust),
          const SizedBox(width: 10),
          Expanded(child: Text('${locked['title'] ?? 'Business reports'}', style: context.tt.titleMedium!.copyWith(color: c.fg, fontWeight: FontWeight.w700))),
        ]),
        if ('${locked['text'] ?? ''}'.isNotEmpty) ...[
          const SizedBox(height: 8),
          Text('${locked['text']}', style: context.tt.bodyMedium!.copyWith(color: c.fg)),
        ],
        if (points.isNotEmpty) ...[
          const SizedBox(height: 10),
          for (final p in points)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 3),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Icon(Icons.check, size: 18, color: c.ok),
                const SizedBox(width: 8),
                Expanded(child: Text(p, style: context.tt.bodyMedium!.copyWith(color: c.fg))),
              ]),
            ),
        ],
        const SizedBox(height: 14),
        Text('Business reports is an add-on. It is turned on in the Sahdev Cloud portal, under Add-ons.',
            style: context.tt.bodySmall!.copyWith(color: c.mute)),
      ]),
    );
  }
}

/// "Collecting your numbers", with the run's step and percent when there are some.
class BizCollecting extends StatelessWidget {
  final String step;
  final int percent;
  const BizCollecting({super.key, this.step = '', this.percent = 0});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return BizCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Icon(Icons.hourglass_top_rounded, size: 20, color: c.rust),
          const SizedBox(width: 10),
          Expanded(child: Text('Collecting your numbers', style: context.tt.titleSmall!.copyWith(color: c.fg, fontWeight: FontWeight.w700))),
        ]),
        const SizedBox(height: 6),
        Text(step.isEmpty ? 'The first snapshot of your WHMCS is being taken. Pull down to check again.' : '$step. Pull down to check again.',
            style: context.tt.bodyMedium!.copyWith(color: c.mute)),
        if (percent > 0 && percent < 100) ...[
          const SizedBox(height: 10),
          Semantics(label: 'Progress $percent percent', child: LinearProgressIndicator(value: percent / 100, minHeight: 6, borderRadius: BorderRadius.circular(3))),
        ],
      ]),
    );
  }
}

/// A scrolling row of pick chips, each at least 48 px high. [count] shows after the label when given.
class BizChips extends StatelessWidget {
  final List<({String label, bool selected, VoidCallback onTap, int? count, bool locked})> items;
  const BizChips(this.items, {super.key});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SizedBox(
      height: 56,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
        itemCount: items.length,
        separatorBuilder: (_, __) => const SizedBox(width: 8),
        itemBuilder: (context, i) {
          final it = items[i];
          final fg = it.selected ? c.rust : c.fg;
          return Semantics(
            button: true,
            selected: it.selected,
            label: '${it.label}${it.count == null ? '' : ', ${it.count}'}${it.locked ? ', locked' : ''}',
            excludeSemantics: true,
            child: InkWell(
              borderRadius: BorderRadius.circular(24),
              onTap: it.onTap,
              child: Container(
                constraints: const BoxConstraints(minHeight: 48),
                padding: const EdgeInsets.symmetric(horizontal: 16),
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: it.selected ? c.peach : Colors.transparent,
                  border: Border.all(color: it.selected ? c.rust : c.line2),
                  borderRadius: BorderRadius.circular(24),
                ),
                child: Row(mainAxisSize: MainAxisSize.min, children: [
                  if (it.locked) Padding(padding: const EdgeInsets.only(right: 6), child: Icon(Icons.lock_outline, size: 16, color: c.mute)),
                  Text(it.label, style: context.tt.labelLarge!.copyWith(color: fg, fontWeight: FontWeight.w600)),
                  if (it.count != null)
                    Padding(
                      padding: const EdgeInsets.only(left: 6),
                      child: Text('${it.count}', style: context.tt.labelMedium!.copyWith(color: it.selected ? c.rust : c.mute, fontFeatures: SdText.tabular)),
                    ),
                ]),
              ),
            ),
          );
        },
      ),
    );
  }
}
