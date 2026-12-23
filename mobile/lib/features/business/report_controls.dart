import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';

const bizControlTypes = {'choice', 'select', 'number', 'date', 'text'};

/// The controls row of a report: choice, select, number, date and text. A control of an unknown type is
/// left out. [onChanged] gets the control's key and new value; the report then reloads with every value.
class BizControls extends StatelessWidget {
  final List<Map<String, dynamic>> controls;
  final void Function(String key, Object value) onChanged;
  const BizControls({super.key, required this.controls, required this.onChanged});

  @override
  Widget build(BuildContext context) {
    final known = [for (final c in controls) if (bizControlTypes.contains('${c['type']}')) c];
    if (known.isEmpty) return const SizedBox.shrink();
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      for (final c in known)
        Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: _Control(key: ValueKey('ctl-${c['key']}'), control: c, onChanged: (v) => onChanged('${c['key']}', v)),
        ),
    ]);
  }
}

class _Control extends StatelessWidget {
  final Map<String, dynamic> control;
  final void Function(Object value) onChanged;
  const _Control({super.key, required this.control, required this.onChanged});

  List<(String, String)> get _options => [
        for (final o in (control['options'] as List? ?? const []))
          if (o is Map) ('${o['value']}', '${o['label'] ?? o['value']}'),
      ];

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final label = '${control['label'] ?? ''}';
    final hint = '${control['hint'] ?? ''}';
    final value = control['value'];
    final Widget field;
    switch ('${control['type']}') {
      case 'choice':
        field = Wrap(spacing: 8, runSpacing: 8, children: [
          for (final (v, l) in _options.take(5))
            Semantics(
              button: true,
              selected: '$value' == v,
              child: InkWell(
                borderRadius: BorderRadius.circular(24),
                onTap: () => '$value' == v ? null : onChanged(v),
                child: Container(
                  constraints: const BoxConstraints(minHeight: 48, minWidth: 64),
                  padding: const EdgeInsets.symmetric(horizontal: 16),
                  decoration: BoxDecoration(
                    color: '$value' == v ? c.peach : Colors.transparent,
                    border: Border.all(color: '$value' == v ? c.rust : c.line2),
                    borderRadius: BorderRadius.circular(24),
                  ),
                  child: Center(widthFactor: 1, child: Text(l, style: context.tt.labelLarge!.copyWith(color: '$value' == v ? c.rust : c.fg, fontWeight: FontWeight.w600))),
                ),
              ),
            ),
        ]);
      case 'select':
        final current = _options.where((o) => o.$1 == '$value').map((o) => o.$2).firstOrNull ?? '$value';
        field = PopupMenuButton<String>(
          tooltip: 'Choose $label',
          onSelected: onChanged,
          itemBuilder: (_) => [for (final (v, l) in _options) PopupMenuItem(value: v, child: Text(l))],
          child: Container(
            constraints: const BoxConstraints(minHeight: 48),
            padding: const EdgeInsets.symmetric(horizontal: 14),
            decoration: BoxDecoration(border: Border.all(color: c.line2), borderRadius: BorderRadius.circular(12)),
            child: Row(children: [
              Expanded(child: Text(current, style: context.tt.bodyMedium!.copyWith(color: c.fg))),
              Icon(Icons.arrow_drop_down, color: c.mute),
            ]),
          ),
        );
      case 'number':
        field = _TextField(
          initial: value == null ? '' : '$value',
          numeric: true,
          suffix: '${control['suffix'] ?? ''}',
          semanticsLabel: label,
          applyOnBlur: true,
          onApply: (t) {
            final n = num.tryParse(t.replaceAll(',', '.'));
            if (n != null && n != value) onChanged(n);
          },
        );
      case 'date':
        field = Semantics(
          button: true,
          label: '$label, $value',
          child: InkWell(
            borderRadius: BorderRadius.circular(12),
            onTap: () async {
              final now = DateTime.now();
              final cur = DateTime.tryParse('$value') ?? now;
              final picked = await showDatePicker(
                  context: context, initialDate: cur, firstDate: DateTime(now.year - 5), lastDate: DateTime(now.year + 5));
              if (picked == null) return;
              final s = '${picked.year.toString().padLeft(4, '0')}-${picked.month.toString().padLeft(2, '0')}-${picked.day.toString().padLeft(2, '0')}';
              if (s != '$value') onChanged(s);
            },
            child: Container(
              constraints: const BoxConstraints(minHeight: 48),
              padding: const EdgeInsets.symmetric(horizontal: 14),
              decoration: BoxDecoration(border: Border.all(color: c.line2), borderRadius: BorderRadius.circular(12)),
              child: Row(children: [
                Expanded(child: Text('$value', style: context.tt.bodyMedium!.copyWith(color: c.fg, fontFeatures: SdText.tabular))),
                Icon(Icons.calendar_today_outlined, size: 18, color: c.mute),
              ]),
            ),
          ),
        );
      default: // text
        final max = (control['max'] as num?)?.toInt() ?? 200;
        field = _TextField(
          initial: value == null ? '' : '$value',
          maxLength: max,
          placeholder: '${control['placeholder'] ?? ''}',
          semanticsLabel: label,
          button: '${control['button'] ?? ''}'.isEmpty ? 'Apply' : '${control['button']}',
          onApply: (t) {
            final s = t.trim();
            if (s.isNotEmpty || '$value'.isNotEmpty) onChanged(s.length > max ? s.substring(0, max) : s);
          },
        );
    }
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      if (label.isNotEmpty) Padding(padding: const EdgeInsets.only(bottom: 6), child: Text(label, style: context.tt.labelMedium!.copyWith(color: c.mute, fontWeight: FontWeight.w600))),
      field,
      if (hint.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text(hint, style: context.tt.bodySmall!.copyWith(color: c.mute))),
    ]);
  }
}

/// A one-line field. A number applies on the keyboard's send key or when the field loses focus; a text field
/// (the one with a [button]) applies on the send key or its button, never on every key and not on blur.
class _TextField extends StatefulWidget {
  final String initial;
  final bool numeric, applyOnBlur;
  final String suffix, placeholder, semanticsLabel;
  final String? button;
  final int? maxLength;
  final void Function(String) onApply;
  const _TextField({
    required this.initial,
    required this.onApply,
    required this.semanticsLabel,
    this.numeric = false,
    this.applyOnBlur = false,
    this.suffix = '',
    this.placeholder = '',
    this.button,
    this.maxLength,
  });

  @override
  State<_TextField> createState() => _TextFieldState();
}

class _TextFieldState extends State<_TextField> {
  late final TextEditingController _ctl = TextEditingController(text: widget.initial);
  final _focus = FocusNode();

  @override
  void initState() {
    super.initState();
    _focus.addListener(() {
      if (!_focus.hasFocus && widget.applyOnBlur) widget.onApply(_ctl.text);
    });
  }

  @override
  void didUpdateWidget(_TextField old) {
    super.didUpdateWidget(old);
    if (old.initial != widget.initial && !_focus.hasFocus) _ctl.text = widget.initial;
  }

  @override
  void dispose() {
    _ctl.dispose();
    _focus.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final field = Semantics(label: widget.semanticsLabel, child: TextField(
      controller: _ctl,
      focusNode: _focus,
      keyboardType: widget.numeric ? const TextInputType.numberWithOptions(decimal: true, signed: true) : TextInputType.text,
      textInputAction: widget.numeric ? TextInputAction.done : TextInputAction.send,
      inputFormatters: [
        if (widget.numeric) FilteringTextInputFormatter.allow(RegExp(r'[0-9.,\-]')),
        if (widget.maxLength != null) LengthLimitingTextInputFormatter(widget.maxLength),
      ],
      onSubmitted: widget.onApply,
      decoration: InputDecoration(
        isDense: false,
        hintText: widget.placeholder.isEmpty ? null : widget.placeholder,
        suffixText: widget.suffix.isEmpty ? null : widget.suffix,
        constraints: const BoxConstraints(minHeight: 48),
      ),
    ));
    if (widget.button == null) return field;
    return Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Expanded(child: field),
      const SizedBox(width: 8),
      SizedBox(height: 48, child: FilledButton(onPressed: () => widget.onApply(_ctl.text), child: Text(widget.button!))),
    ]);
  }
}
