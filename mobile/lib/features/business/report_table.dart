import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';

/// Colour of a cell or tile `tone`: good, bad, warn or muted. Status only, never a series colour.
Color? bizToneColor(BuildContext context, Object? tone) {
  final c = context.sd;
  return switch ('$tone') {
    'good' => c.ok,
    'bad' => c.bad,
    'warn' => c.warn,
    'muted' => c.mute,
    _ => null,
  };
}

/// What a cell shows: its `d`, or the plain value itself.
String bizCellText(Object? cell, [String type = 'text']) {
  if (cell == null) return '';
  if (cell is Map) return '${cell['d'] ?? cell['v'] ?? ''}';
  if (cell is num && type == 'percent') return '$cell%';
  return '$cell';
}

bool _isNumber(String type) => type == 'money' || type == 'number' || type == 'percent';

/// One cell: text in its tone, a tappable link when it has `href`, or several inline `links`.
class BizCell extends StatelessWidget {
  final Object? cell;
  final String type;
  final void Function(String href)? onLink;
  final TextAlign align;
  final bool bold;
  const BizCell({super.key, required this.cell, this.type = 'text', this.onLink, this.align = TextAlign.start, this.bold = false});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final map = cell is Map ? cell as Map : const {};
    final text = bizCellText(cell, type);
    final tone = bizToneColor(context, map['tone']);
    final href = '${map['href'] ?? ''}';
    final links = [
      for (final l in (map['links'] as List? ?? const []))
        if (l is Map && '${l['href'] ?? ''}'.isNotEmpty) l,
    ];
    final number = _isNumber(type);
    final base = type == 'mono'
        ? SdText.mono(context, size: 13, color: tone ?? c.fg, weight: bold ? FontWeight.w600 : FontWeight.w400)
        : context.tt.bodyMedium!.copyWith(
            color: tone ?? c.fg,
            fontWeight: bold ? FontWeight.w600 : FontWeight.w400,
            fontFeatures: number ? SdText.tabular : null);
    if (links.isNotEmpty && onLink != null) {
      return Wrap(alignment: align == TextAlign.end ? WrapAlignment.end : WrapAlignment.start, spacing: 4, children: [
        if (text.isNotEmpty) Padding(padding: const EdgeInsets.symmetric(vertical: 14), child: Text(text, style: base)),
        for (final l in links) _Link('${l['d'] ?? l['label'] ?? ''}', () => onLink!('${l['href']}'), base.copyWith(color: c.rust, fontWeight: FontWeight.w600)),
      ]);
    }
    if (text.isEmpty) return Text('—', textAlign: align, style: base.copyWith(color: c.soft));
    if (href.isNotEmpty && onLink != null) return _Link(text, () => onLink!(href), base.copyWith(color: c.rust, fontWeight: FontWeight.w600), align);
    return Text(text, textAlign: align, style: base);
  }
}

class _Link extends StatelessWidget {
  final String text;
  final VoidCallback onTap;
  final TextStyle style;
  final TextAlign align;
  const _Link(this.text, this.onTap, this.style, [this.align = TextAlign.start]);

  @override
  Widget build(BuildContext context) => Semantics(
        link: true,
        child: InkWell(
          onTap: onTap,
          borderRadius: BorderRadius.circular(8),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 48, minWidth: 48),
            child: Align(
              alignment: align == TextAlign.end ? Alignment.centerRight : Alignment.centerLeft,
              widthFactor: 1,
              child: Text(text, textAlign: align, style: style.copyWith(decoration: TextDecoration.underline, decorationColor: style.color)),
            ),
          ),
        ),
      );
}

/// A table section. Wide tables do not shrink on a phone: each row is a block, the first column its title
/// and the others label and value pairs. A table with two columns stays a simple list.
class BizTable extends StatelessWidget {
  final Map<String, dynamic> section;
  final void Function(String href)? onLink;
  final void Function(int page)? onPage;
  const BizTable({super.key, required this.section, this.onLink, this.onPage});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final cols = [
      for (final col in (section['columns'] as List? ?? const []))
        if (col is Map) {'key': '${col['key']}', 'label': '${col['label'] ?? col['key']}', 'type': '${col['type'] ?? 'text'}'},
    ];
    final rows = [for (final r in (section['rows'] as List? ?? const [])) if (r is Map) r];
    final page = (section['page'] as num?)?.toInt() ?? 1;
    final per = (section['per_page'] as num?)?.toInt() ?? 0;
    final total = (section['total'] as num?)?.toInt() ?? rows.length;
    final pages = per > 0 ? (total + per - 1) ~/ per : 1;
    final note = '${section['note'] ?? ''}';

    if (cols.isEmpty) return const SizedBox.shrink();
    if (rows.isEmpty) {
      return Padding(
        padding: const EdgeInsets.symmetric(vertical: 8),
        child: Text('${section['empty'] ?? 'Nothing to show yet.'}', style: context.tt.bodyMedium!.copyWith(color: c.mute)),
      );
    }
    final simple = cols.length <= 2;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      for (var i = 0; i < rows.length; i++) ...[
        if (i > 0) Divider(height: 1, color: c.line),
        simple ? _SimpleRow(cols: cols, row: rows[i], onLink: onLink) : _Block(cols: cols, row: rows[i], onLink: onLink),
      ],
      if (note.isNotEmpty)
        Padding(padding: const EdgeInsets.only(top: 8), child: Text(note, style: context.tt.bodySmall!.copyWith(color: c.mute))),
      if (pages > 1 && onPage != null)
        Padding(
          padding: const EdgeInsets.only(top: 6),
          child: Row(children: [
            TextButton.icon(
              onPressed: page > 1 ? () => onPage!(page - 1) : null,
              icon: const Icon(Icons.chevron_left, size: 20),
              label: const Text('Previous'),
            ),
            Expanded(child: Text('Page $page of $pages', textAlign: TextAlign.center, style: context.tt.bodySmall!.copyWith(color: c.mute))),
            TextButton.icon(
              onPressed: page < pages ? () => onPage!(page + 1) : null,
              icon: const Icon(Icons.chevron_right, size: 20),
              label: const Text('Next'),
              iconAlignment: IconAlignment.end,
            ),
          ]),
        ),
    ]);
  }
}

class _SimpleRow extends StatelessWidget {
  final List<Map<String, String>> cols;
  final Map row;
  final void Function(String href)? onLink;
  const _SimpleRow({required this.cols, required this.row, this.onLink});

  @override
  Widget build(BuildContext context) {
    final a = cols[0], b = cols.length > 1 ? cols[1] : null;
    return ConstrainedBox(
      constraints: const BoxConstraints(minHeight: 48),
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 8),
        child: Row(crossAxisAlignment: CrossAxisAlignment.center, children: [
          Expanded(child: BizCell(cell: row[a['key']], type: a['type']!, onLink: onLink)),
          if (b != null) ...[
            const SizedBox(width: 12),
            Flexible(child: BizCell(cell: row[b['key']], type: b['type']!, onLink: onLink, align: TextAlign.end)),
          ],
        ]),
      ),
    );
  }
}

class _Block extends StatelessWidget {
  final List<Map<String, String>> cols;
  final Map row;
  final void Function(String href)? onLink;
  const _Block({required this.cols, required this.row, this.onLink});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final first = cols.first;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 10),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        BizCell(cell: row[first['key']], type: first['type']!, onLink: onLink, bold: true),
        const SizedBox(height: 4),
        for (final col in cols.skip(1))
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 2),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Expanded(flex: 4, child: Text(col['label']!, style: context.tt.bodySmall!.copyWith(color: c.mute))),
              const SizedBox(width: 10),
              Expanded(flex: 6, child: BizCell(cell: row[col['key']], type: col['type']!, onLink: onLink, align: _isNumber(col['type']!) || col['type'] == 'mono' ? TextAlign.end : TextAlign.start)),
            ]),
          ),
      ]),
    );
  }
}
