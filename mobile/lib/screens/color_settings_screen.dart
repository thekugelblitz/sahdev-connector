import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../config/accents.dart';
import '../config/theme_config.dart';
import '../providers/theme_provider.dart';
import '../ui/sd_ui.dart';

/// The bottom tabs, in order: a multi-colour accent gives each its own colour.
const sdTabs = <(String, IconData)>[
  ('Chats', Icons.chat_bubble_rounded),
  ('Tickets', Icons.confirmation_number_rounded),
  ('Clients', Icons.people_rounded),
  ('Services', Icons.dns_rounded),
  ('Invoices', Icons.receipt_long_rounded),
];

const _multiNotes = {
  'spectrum': 'Blue, violet, green, cyan and amber',
  'sunset': 'Coral, pink, purple and gold',
  'lagoon': 'Teal, blue, violet and green',
  'mix': 'You pick a color for each tab',
};

/// Settings › Colors: the app's accent. One colour (the Sahdev orange, a preset or any custom
/// colour) or a multi-colour set where each bottom tab takes its own. The app changes as you tap.
class ColorSettingsScreen extends StatelessWidget {
  const ColorSettingsScreen({super.key});

  Future<void> _editMix(BuildContext context, ThemeProvider themeProv) async {
    final colors = await showSdSheet<List<Color>>(context, builder: (_) => _MixSheet(initial: themeProv.mixColors));
    if (colors != null) await themeProv.setAccent(SdAccent.mix(colors));
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final themeProv = context.watch<ThemeProvider>();
    final accent = themeProv.accent;

    return Scaffold(
      appBar: AppBar(title: const Text('Colors')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
        children: [
          const AccentPreview(),
          SdSectionTitle('One color', trailing: accent.isMulti ? null : Text(accent.name, style: context.tt.bodySmall)),
          AccentSwatches(
            selected: accent,
            customColor: themeProv.customColor,
            onPick: themeProv.setAccent,
            onCustom: () async {
              final color = await pickCustomColor(context, initial: themeProv.customColor, title: 'Custom color');
              if (color != null) await themeProv.setAccent(SdAccent.custom(color));
            },
          ),
          const SdSectionTitle('Multi-color'),
          Padding(
            padding: const EdgeInsets.fromLTRB(4, 0, 4, 10),
            child: Text('Each tab at the bottom takes its own color, and so does its screen.', style: context.tt.bodySmall),
          ),
          SdPanel(children: [
            for (final a in [...SdAccent.multis, SdAccent.mix(themeProv.mixColors)])
              _MultiRow(
                accent: a,
                selected: accent.key == a.key,
                onTap: () {
                  HapticFeedback.selectionClick();
                  themeProv.setAccent(a);
                },
                onEdit: a.key == 'mix' ? () => _editMix(context, themeProv) : null,
              ),
          ]),
          if (accent != SdAccent.kiln) ...[
            const SizedBox(height: 16),
            Align(
              alignment: Alignment.centerLeft,
              child: TextButton.icon(
                key: const Key('accent-reset'),
                onPressed: () => themeProv.setAccent(SdAccent.kiln),
                icon: const Icon(Icons.restart_alt_rounded, size: 20),
                label: const Text('Back to Sahdev orange'),
              ),
            ),
          ],
          const SizedBox(height: 12),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 4),
            child: Text(
              'Light colors are deepened a little on buttons and links, so white text and small text stay easy to read.',
              style: context.tt.bodySmall!.copyWith(color: c.soft),
            ),
          ),
        ],
      ),
    );
  }
}

/// A small, real slice of the app in the current colours: a live pill, a switch, a reply button,
/// a link and the bottom tabs. For looking only.
class AccentPreview extends StatelessWidget {
  const AccentPreview({super.key});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final themeProv = context.watch<ThemeProvider>();
    final dark = Theme.of(context).brightness == Brightness.dark;
    final tabs = [for (var i = 0; i < sdTabs.length; i++) themeProv.tabColors(i, dark: dark)];

    return Semantics(
      label: 'Preview of ${themeProv.accent.name}',
      child: ExcludeSemantics(
        child: IgnorePointer(
          child: SdPanel(children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 14, 12, 14),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  const SdPill('AI is answering', tone: SdTone.brand),
                  const Spacer(),
                  Text('Auto-reply', style: context.tt.bodySmall),
                  const SizedBox(width: 4),
                  Transform.scale(scale: 0.85, child: Switch(value: true, onChanged: (_) {})),
                ]),
                const SizedBox(height: 10),
                Text('Can you move my site to the new plan?', style: context.tt.bodyLarge),
                const SizedBox(height: 4),
                Text('Ananya Iyer · Sales', style: context.tt.bodySmall),
                const SizedBox(height: 14),
                Row(children: [
                  FilledButton(onPressed: () {}, child: const Text('Reply')),
                  const SizedBox(width: 8),
                  TextButton(onPressed: () {}, child: const Text('Open ticket')),
                ]),
              ]),
            ),
            Container(
              color: c.nav,
              padding: const EdgeInsets.fromLTRB(6, 8, 6, 10),
              child: Row(children: [
                for (var i = 0; i < sdTabs.length; i++)
                  Expanded(
                    child: Column(mainAxisSize: MainAxisSize.min, children: [
                      Container(
                        width: 48,
                        height: 28,
                        decoration: BoxDecoration(color: i == 0 ? tabs[0].peach : null, borderRadius: BorderRadius.circular(14)),
                        child: Icon(sdTabs[i].$2, size: 18, color: i == 0 || themeProv.accent.isMulti ? tabs[i].rust : c.mute),
                      ),
                      const SizedBox(height: 4),
                      Text(sdTabs[i].$1, style: context.tt.labelSmall!.copyWith(fontSize: 11, color: i == 0 ? c.fg : c.mute)),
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

/// The single colours as round swatches, then "Custom". Used here and on the Get started pages.
class AccentSwatches extends StatelessWidget {
  final SdAccent selected;
  final Color customColor;
  final ValueChanged<SdAccent> onPick;
  final VoidCallback? onCustom;
  final double size;

  const AccentSwatches({
    super.key,
    required this.selected,
    required this.customColor,
    required this.onPick,
    this.onCustom,
    this.size = 48,
  });

  @override
  Widget build(BuildContext context) {
    return Wrap(spacing: 10, runSpacing: 12, children: [
      for (final a in SdAccent.singles)
        _Swatch(
          key: Key('accent-${a.key}'),
          color: a.primary,
          label: a.name,
          size: size,
          selected: selected.key == a.key,
          onTap: () {
            HapticFeedback.selectionClick();
            onPick(a);
          },
        ),
      if (onCustom != null)
        _Swatch(
          key: const Key('accent-custom'),
          color: selected.key == 'custom' ? customColor : null,
          label: 'Custom color',
          size: size,
          selected: selected.key == 'custom',
          onTap: onCustom!,
        ),
    ]);
  }
}

class _Swatch extends StatelessWidget {
  final Color? color; // null: the rainbow "custom" swatch
  final String label;
  final double size;
  final bool selected;
  final VoidCallback onTap;

  const _Swatch({super.key, required this.color, required this.label, required this.size, required this.selected, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final fill = color;
    final onFill = fill != null && fill.computeLuminance() > 0.45 ? const Color(0xFF141210) : Colors.white;
    final rainbow = SweepGradient(colors: [
      for (var h = 0; h <= 360; h += 60) HSVColor.fromAHSV(1, h.toDouble(), 0.8, 0.95).toColor(),
    ]);
    return Semantics(
      button: true,
      inMutuallyExclusiveGroup: true,
      checked: selected,
      label: label,
      child: Tooltip(
        message: label,
        excludeFromSemantics: true,
        child: InkResponse(
          onTap: onTap,
          radius: size * 0.6,
          child: AnimatedContainer(
            duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 180),
            curve: Curves.easeOutCubic,
            width: size,
            height: size,
            padding: EdgeInsets.all(selected ? 3 : 0),
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              border: Border.all(color: selected ? c.fg : Colors.transparent, width: 2),
            ),
            child: DecoratedBox(
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                color: fill,
                gradient: fill == null ? rainbow : null,
                border: fill != null && fill.computeLuminance() > 0.7 ? Border.all(color: c.line2) : null,
              ),
              child: Center(
                child: selected
                    ? Icon(Icons.check_rounded, size: size * 0.42, color: onFill)
                    : fill == null
                        ? Container(
                            width: size * 0.5,
                            height: size * 0.5,
                            decoration: BoxDecoration(color: c.surface, shape: BoxShape.circle),
                            child: Icon(Icons.add_rounded, size: size * 0.34, color: c.fg),
                          )
                        : null,
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _MultiRow extends StatelessWidget {
  final SdAccent accent;
  final bool selected;
  final VoidCallback onTap;
  final VoidCallback? onEdit;

  const _MultiRow({required this.accent, required this.selected, required this.onTap, this.onEdit});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Semantics(
      inMutuallyExclusiveGroup: true,
      checked: selected,
      child: ListTile(
        key: Key('accent-${accent.key}'),
        onTap: onTap,
        leading: SizedBox(width: 72, child: Align(alignment: Alignment.centerLeft, child: SdAccentDots(accent, size: 20))),
        title: Text(accent.name),
        subtitle: Text(_multiNotes[accent.key] ?? ''),
        trailing: Row(mainAxisSize: MainAxisSize.min, children: [
          if (selected) Icon(Icons.check_circle_rounded, color: c.rust),
          if (onEdit != null)
            IconButton(
              key: const Key('accent-mix-edit'),
              tooltip: 'Choose the colors of your mix',
              onPressed: onEdit,
              icon: const Icon(Icons.tune_rounded),
            ),
        ]),
      ),
    );
  }
}

/// Opens the custom colour picker. Returns the colour, or null when closed without choosing.
Future<Color?> pickCustomColor(BuildContext context, {required Color initial, required String title}) =>
    showSdSheet<Color>(context, builder: (_) => _CustomColorSheet(initial: initial, title: title));

class _CustomColorSheet extends StatefulWidget {
  final Color initial;
  final String title;
  const _CustomColorSheet({required this.initial, required this.title});

  @override
  State<_CustomColorSheet> createState() => _CustomColorSheetState();
}

class _CustomColorSheetState extends State<_CustomColorSheet> {
  late Color _color = widget.initial;
  late double _hue = HSLColor.fromColor(widget.initial).hue;
  late final _hex = TextEditingController(text: SdAccent.hex(widget.initial));
  final _hexFocus = FocusNode();

  @override
  void dispose() {
    _hex.dispose();
    _hexFocus.dispose();
    super.dispose();
  }

  void _set(Color color, {double? hue, bool fromField = false}) {
    setState(() {
      _color = color;
      _hue = hue ?? HSLColor.fromColor(color).hue;
    });
    if (!fromField) _hex.text = SdAccent.hex(color);
  }

  void _setHue(double hue) {
    final hsl = HSLColor.fromColor(_color);
    // A grey has no hue to move: give it colour so the bar does something.
    _set(
      hsl.withHue(hue).withSaturation(math.max(hsl.saturation, 0.6)).withLightness(hsl.lightness.clamp(0.28, 0.68)).toColor(),
      hue: hue,
    );
  }

  /// Six shades of the current hue, deep to light.
  List<Color> get _shades => [
        for (final (s, l) in const [(0.70, 0.30), (0.75, 0.38), (0.78, 0.46), (0.80, 0.54), (0.78, 0.62), (0.70, 0.70)])
          HSLColor.fromAHSL(1, _hue, s, l).toColor(),
      ];

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final base = Theme.of(context).brightness == Brightness.dark ? SdColors.dark : SdColors.light;
    final tokens = base.accented(_color);
    final adjusted = tokens.btn.toARGB32() != _color.toARGB32();

    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text(widget.title, style: context.tt.titleLarge),
        const SizedBox(height: 16),
        // What the colour becomes in the app: a button, a link and a soft tint.
        ExcludeSemantics(
          child: Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(color: tokens.peach, borderRadius: BorderRadius.circular(14)),
            child: Row(children: [
              Container(
                width: 36,
                height: 36,
                decoration: BoxDecoration(color: _color, shape: BoxShape.circle, border: Border.all(color: c.surface, width: 2)),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Text('Open ticket', style: context.tt.labelLarge!.copyWith(color: tokens.rust)),
              ),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                decoration: BoxDecoration(color: tokens.btn, borderRadius: BorderRadius.circular(10)),
                child: Text('Reply', style: context.tt.labelLarge!.copyWith(color: Colors.white)),
              ),
            ]),
          ),
        ),
        const SizedBox(height: 20),
        _HueBar(hue: _hue, onChanged: _setHue),
        const SizedBox(height: 16),
        Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          for (final (i, shade) in _shades.indexed)
            _Swatch(
              key: Key('shade-$i'),
              color: shade,
              label: 'Shade ${i + 1} of 6',
              size: 40,
              selected: shade.toARGB32() == _color.toARGB32(),
              onTap: () => _set(shade, hue: _hue),
            ),
        ]),
        const SizedBox(height: 18),
        TextField(
          key: const Key('custom-hex'),
          controller: _hex,
          focusNode: _hexFocus,
          maxLength: 7,
          textCapitalization: TextCapitalization.characters,
          style: SdText.mono(context, size: 15, color: c.fg),
          inputFormatters: [FilteringTextInputFormatter.allow(RegExp('[#0-9a-fA-F]'))],
          decoration: const InputDecoration(labelText: 'Hex code', prefixText: '#  ', counterText: ''),
          onChanged: (v) {
            final color = SdAccent.parseHex(v);
            if (color != null && v.replaceFirst('#', '').length == 6) _set(color, fromField: true);
          },
        ),
        if (adjusted)
          Padding(
            padding: const EdgeInsets.only(top: 8, left: 4),
            child: Text('Buttons use a deeper shade of this color so white text stays readable.', style: context.tt.bodySmall),
          ),
        const SizedBox(height: 20),
        FilledButton(
          key: const Key('custom-use'),
          onPressed: () => Navigator.of(context).pop(_color),
          child: const Text('Use this color'),
        ),
      ]),
    );
  }
}

/// A draggable rainbow bar that picks the hue. Screen readers step it by 10 degrees; the hex field
/// is the precise way in.
class _HueBar extends StatelessWidget {
  final double hue;
  final ValueChanged<double> onChanged;
  const _HueBar({required this.hue, required this.onChanged});

  @override
  Widget build(BuildContext context) {
    const thumb = 30.0;
    return LayoutBuilder(builder: (context, box) {
      final w = box.maxWidth;
      void at(double dx) => onChanged(((dx - thumb / 2) / (w - thumb)).clamp(0.0, 1.0) * 360);
      return Semantics(
        slider: true,
        label: 'Hue',
        value: '${hue.round()} degrees',
        increasedValue: '${((hue + 10) % 360).round()} degrees',
        decreasedValue: '${((hue - 10) % 360).round()} degrees',
        onIncrease: () => onChanged((hue + 10) % 360),
        onDecrease: () => onChanged((hue - 10) % 360),
        child: GestureDetector(
          key: const Key('custom-hue'),
          behavior: HitTestBehavior.opaque,
          onTapDown: (d) => at(d.localPosition.dx),
          onHorizontalDragUpdate: (d) => at(d.localPosition.dx),
          child: SizedBox(
            height: 44,
            child: Stack(alignment: Alignment.centerLeft, children: [
              Container(
                height: 26,
                margin: const EdgeInsets.symmetric(horizontal: 4),
                decoration: BoxDecoration(
                  borderRadius: BorderRadius.circular(13),
                  gradient: LinearGradient(colors: [
                    for (var h = 0; h <= 360; h += 30) HSVColor.fromAHSV(1, h.toDouble(), 0.8, 0.95).toColor(),
                  ]),
                ),
              ),
              Positioned(
                left: hue / 360 * (w - thumb),
                child: Container(
                  width: thumb,
                  height: thumb,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: HSVColor.fromAHSV(1, hue, 0.8, 0.95).toColor(),
                    border: Border.all(color: Colors.white, width: 3),
                    boxShadow: const [BoxShadow(color: Color(0x40000000), blurRadius: 6, offset: Offset(0, 2))],
                  ),
                ),
              ),
            ]),
          ),
        ),
      );
    });
  }
}

/// "Your mix": a colour for each bottom tab.
class _MixSheet extends StatefulWidget {
  final List<Color> initial;
  const _MixSheet({required this.initial});

  @override
  State<_MixSheet> createState() => _MixSheetState();
}

class _MixSheetState extends State<_MixSheet> {
  late final List<Color> _colors = [
    for (var i = 0; i < sdTabs.length; i++) widget.initial.isEmpty ? SdAccent.mixStart[i] : widget.initial[i % widget.initial.length],
  ];

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('Your mix', style: context.tt.titleLarge),
        const SizedBox(height: 4),
        Text('Pick a color for each tab.', style: context.tt.bodySmall),
        const SizedBox(height: 16),
        SdPanel(children: [
          for (var i = 0; i < sdTabs.length; i++)
            ListTile(
              key: Key('mix-tab-$i'),
              leading: Icon(sdTabs[i].$2, color: SdAccent.legible(_colors[i], c.surface, ratio: 3, lighter: c.paper.computeLuminance() < 0.2)),
              title: Text(sdTabs[i].$1),
              subtitle: Text('#${SdAccent.hex(_colors[i])}', style: SdText.mono(context)),
              trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                Container(width: 28, height: 28, decoration: BoxDecoration(color: _colors[i], shape: BoxShape.circle, border: Border.all(color: c.line2))),
                const SizedBox(width: 6),
                Icon(Icons.chevron_right_rounded, color: c.mute),
              ]),
              onTap: () async {
                final color = await pickCustomColor(context, initial: _colors[i], title: '${sdTabs[i].$1} color');
                if (color != null && mounted) setState(() => _colors[i] = color);
              },
            ),
        ]),
        const SizedBox(height: 20),
        FilledButton(
          key: const Key('mix-use'),
          onPressed: () => Navigator.of(context).pop(List<Color>.of(_colors)),
          child: const Text('Use this mix'),
        ),
      ]),
    );
  }
}
