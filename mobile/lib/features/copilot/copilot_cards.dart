import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../ui/sd_ui.dart';
import '../../widgets/markdown_renderer.dart';

String _s(Object? v) => v == null ? '' : '$v';

/// Only web links open, as in the admin-area Copilot (ui/copilot.js safeUrl).
Uri? copilotSafeUrl(Object? v) {
  final u = Uri.tryParse(_s(v).trim());
  return u != null && (u.scheme == 'https' || u.scheme == 'http') && u.host.isNotEmpty ? u : null;
}

/// A Copilot reply: the same Markdown as the admin area, with pipe tables drawn as scrolling tables.
class CopilotMarkdown extends StatelessWidget {
  final String text;
  const CopilotMarkdown(this.text, {super.key});

  static bool _sep(String l) => RegExp(r'^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$').hasMatch(l);
  static List<String> _cells(String l) {
    var t = l.trim();
    if (t.startsWith('|')) t = t.substring(1);
    if (t.endsWith('|')) t = t.substring(0, t.length - 1);
    return t.split('|').map((e) => e.trim()).toList();
  }

  @override
  Widget build(BuildContext context) {
    final lines = text.split('\n');
    final parts = <Widget>[];
    final buf = <String>[];
    void flush() {
      final t = buf.join('\n').trim();
      if (t.isNotEmpty) parts.add(MarkdownRenderer(text: t));
      buf.clear();
    }

    var inCode = false;
    for (var i = 0; i < lines.length; i++) {
      final l = lines[i];
      if (l.trimLeft().startsWith('```')) inCode = !inCode;
      if (!inCode && l.trim().startsWith('|') && i + 1 < lines.length && _sep(lines[i + 1])) {
        flush();
        final head = _cells(l);
        final rows = <List<String>>[];
        i += 2;
        while (i < lines.length && lines[i].trim().startsWith('|')) {
          rows.add(_cells(lines[i]));
          i++;
        }
        i--;
        parts.add(CopilotTable(head: head, rows: rows));
        continue;
      }
      buf.add(l);
    }
    flush();
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      for (final p in parts) Padding(padding: const EdgeInsets.only(bottom: 6), child: p),
    ]);
  }
}

class CopilotTable extends StatelessWidget {
  final List<String> head;
  final List<List<String>> rows;
  const CopilotTable({super.key, required this.head, required this.rows});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final cell = context.tt.bodySmall;
    return Container(
      decoration: BoxDecoration(border: Border.all(color: c.line), borderRadius: BorderRadius.circular(12)),
      clipBehavior: Clip.antiAlias,
      child: SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: Table(
          defaultColumnWidth: const IntrinsicColumnWidth(),
          border: TableBorder(horizontalInside: BorderSide(color: c.line)),
          children: [
            TableRow(
              decoration: BoxDecoration(color: c.sand),
              children: [for (final h in head) Padding(padding: const EdgeInsets.fromLTRB(12, 8, 12, 8), child: Text(h, style: cell?.copyWith(fontWeight: FontWeight.w600)))],
            ),
            for (final r in rows)
              TableRow(children: [
                for (var i = 0; i < head.length; i++)
                  Padding(
                    padding: const EdgeInsets.fromLTRB(12, 8, 12, 8),
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 220),
                      child: MarkdownRenderer(text: i < r.length ? r[i] : '', style: cell),
                    ),
                  ),
              ]),
          ],
        ),
      ),
    );
  }
}

/// Records Copilot read: title, links, rows with their cells and extra fields, and Next page.
class CopilotRecordsCard extends StatelessWidget {
  final Map<String, dynamic> card;
  final void Function(String prompt)? onNext;
  const CopilotRecordsCard({super.key, required this.card, this.onNext});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final cols = ((card['columns'] as List?) ?? const []).map((e) => _s(e).replaceAll('_', ' ')).toList();
    final rows = ((card['rows'] as List?) ?? const []).whereType<Map>().toList();
    final links = ((card['links'] as List?) ?? const []).whereType<Map>().toList();
    return _Shell(
      icon: Icons.table_rows_rounded,
      title: _s(card['title']).isEmpty ? 'Records' : _s(card['title']),
      subtitle: _s(card['subtitle']),
      children: [
        if (links.isNotEmpty)
          Wrap(spacing: 8, runSpacing: 4, children: [
            for (final l in links)
              if (copilotSafeUrl(l['url']) != null)
                ActionChip(label: Text(_s(l['text'])), onPressed: () => launchUrl(copilotSafeUrl(l['url'])!, mode: LaunchMode.externalApplication)),
          ]),
        if (rows.isEmpty) Text('No matching records in your permitted scope.', style: context.tt.bodySmall?.copyWith(color: c.mute)),
        for (final r in rows) _RecordRow(cols: cols, row: r.cast<String, dynamic>()),
        if (_s(card['next_prompt']).isNotEmpty && onNext != null)
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton.icon(onPressed: () => onNext!(_s(card['next_prompt'])), icon: const Icon(Icons.arrow_forward_rounded, size: 18), label: const Text('Next page')),
          ),
      ],
    );
  }
}

class _RecordRow extends StatelessWidget {
  final List<String> cols;
  final Map<String, dynamic> row;
  const _RecordRow({required this.cols, required this.row});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final cells = ((row['cells'] as List?) ?? const []).map((e) => e is Map ? e.cast<String, dynamic>() : {'text': e}).toList();
    final details = (row['details'] is Map) ? (row['details'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    Widget value(Map<String, dynamic> cell) {
      final url = copilotSafeUrl(cell['url']);
      final text = _s(cell['text']).isEmpty ? '—' : _s(cell['text']);
      if (_s(cell['badge']).isNotEmpty || cell['badge'] == true) return Align(alignment: Alignment.centerLeft, child: SdPill(text));
      if (url != null) {
        return InkWell(
          onTap: () => launchUrl(url, mode: LaunchMode.externalApplication),
          child: Text(text, style: context.tt.bodyMedium?.copyWith(color: c.rust, decoration: TextDecoration.underline, decorationColor: c.rust)),
        );
      }
      return SelectableText(text, style: context.tt.bodyMedium);
    }

    return Container(
      margin: const EdgeInsets.only(top: 8),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: c.surface, borderRadius: BorderRadius.circular(12), border: Border.all(color: c.line)),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        for (var i = 0; i < cells.length; i++)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 2),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              SizedBox(width: 96, child: Text(i < cols.length ? cols[i] : '', style: context.tt.labelSmall?.copyWith(color: c.mute))),
              Expanded(child: value(cells[i])),
            ]),
          ),
        if (details.isNotEmpty)
          Theme(
            data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
            child: ExpansionTile(
              tilePadding: EdgeInsets.zero,
              dense: true,
              title: Text('More fields', style: context.tt.labelMedium),
              children: [
                for (final e in details.entries)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 2),
                    child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      SizedBox(width: 120, child: Text(e.key.replaceAll('_', ' '), style: context.tt.labelSmall?.copyWith(color: c.mute))),
                      Expanded(child: SelectableText(_s(e.value), style: context.tt.bodySmall)),
                    ]),
                  ),
              ],
            ),
          ),
      ]),
    );
  }
}

/// A change Copilot proposes: what changes (before and after), then Confirm & Execute or Dismiss,
/// the administrator password for deletions, and Rollback once it ran. As in the admin area.
class CopilotActionCard extends StatefulWidget {
  final Map<String, dynamic> card;
  final Future<Map<String, dynamic>?> Function(Map<String, dynamic> card, String password) onExecute;
  final Future<Map<String, dynamic>?> Function(int journalId) onRollback;
  const CopilotActionCard({super.key, required this.card, required this.onExecute, required this.onRollback});

  @override
  State<CopilotActionCard> createState() => _CopilotActionCardState();
}

class _CopilotActionCardState extends State<CopilotActionCard> {
  late Map<String, dynamic> _card = widget.card;
  final _pwd = TextEditingController();
  bool _busy = false;
  bool _dismissed = false;
  String? _note;

  @override
  void dispose() {
    _pwd.dispose();
    super.dispose();
  }

  Future<void> _execute() async {
    if (_card['requires_password'] == true && _pwd.text.isEmpty) {
      setState(() => _note = 'Administrator password is required for deletion.');
      return;
    }
    setState(() {
      _busy = true;
      _note = 'Executing the saved plan…';
    });
    final res = await widget.onExecute(_card, _pwd.text);
    if (!mounted) return;
    _pwd.clear();
    setState(() {
      _busy = false;
      if (res == null) {
        _note = null;
        return;
      }
      final ok = res['success'] == true || res['status'] == 'success';
      final j = res['journal_id'];
      _note = '${_s(res['message']).isEmpty ? (ok ? 'Done.' : 'It did not run.') : _s(res['message'])}${ok && j != null ? ' Journal #$j' : ''}';
      if (ok) _card = {..._card, 'status': 'executed', if (j != null) 'journal_id': j, 'can_rollback': res['can_rollback'] ?? true};
    });
  }

  Future<void> _rollback(int id) async {
    final sure = await showSdConfirm(context,
        title: 'Roll back?',
        message: 'Restore every saved database change in this plan? Later conflicting changes will prevent rollback.',
        confirmLabel: 'Roll back',
        destructive: true);
    if (!sure || !mounted) return;
    setState(() => _busy = true);
    final res = await widget.onRollback(id);
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (res == null) return;
      final ok = res['success'] == true || res['status'] == 'success';
      _note = _s(res['message']).isEmpty ? (ok ? 'Rolled back.' : 'Could not roll back.') : _s(res['message']);
      if (ok) _card = {..._card, 'status': 'rolled_back'};
    });
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final plan = (_card['plan'] is Map) ? (_card['plan'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final changes = ((plan['changes'] as List?) ?? const []).whereType<Map>().toList();
    final status = _s(_card['status']).isEmpty ? 'legacy' : _s(_card['status']);
    final journal = int.tryParse(_s(_card['journal_id']));
    final pending = status == 'pending' && _card['can_execute'] == true && !_dismissed;
    final tone = switch (status) { 'executed' => SdTone.ok, 'pending' => SdTone.warn, 'failed' || 'expired' => SdTone.bad, _ => SdTone.neutral };
    return _Shell(
      icon: Icons.auto_fix_high_rounded,
      title: _s(_card['title']).isEmpty ? 'Action plan' : _s(_card['title']),
      subtitle: [_s(_card['target']).isEmpty ? 'Record' : _s(_card['target']), if (_s(_card['expires_at']).isNotEmpty) 'expires ${_card['expires_at']}'].join(' · '),
      trailing: SdPill(status.replaceAll('_', ' '), tone: tone),
      children: [
        if (_s(_card['description']).isNotEmpty) CopilotMarkdown(_s(_card['description'])),
        for (final ch in changes) _Change(change: ch.cast<String, dynamic>()),
        if (plan['currency_id'] != null) Text('Amounts use currency #${plan['currency_id']}.', style: context.tt.bodySmall?.copyWith(color: c.mute)),
        Text(_s(_card['rollback_details']).isEmpty ? 'This older proposal must be regenerated to obtain a verified rollback plan.' : _s(_card['rollback_details']),
            style: context.tt.bodySmall?.copyWith(color: c.mute)),
        if (pending && _card['requires_password'] == true)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: TextField(
              controller: _pwd,
              obscureText: true,
              autocorrect: false,
              enableSuggestions: false,
              decoration: const InputDecoration(hintText: 'Administrator password for deletion', isDense: true),
            ),
          ),
        if (_note != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(_note!, style: context.tt.bodySmall)),
        if (pending || (status == 'executed' && journal != null && _card['can_rollback'] != false))
          Padding(
            padding: const EdgeInsets.only(top: 10),
            child: Wrap(spacing: 8, runSpacing: 8, children: [
              if (pending) ...[
                FilledButton.icon(
                  onPressed: _busy ? null : _execute,
                  style: FilledButton.styleFrom(backgroundColor: c.btn, foregroundColor: Colors.white),
                  icon: _busy ? const SizedBox.square(dimension: 16, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)) : const Icon(Icons.check_rounded, size: 18),
                  label: const Text('Confirm & Execute'),
                ),
                OutlinedButton(onPressed: _busy ? null : () => setState(() => _dismissed = true), child: const Text('Dismiss')),
              ],
              if (status == 'executed' && journal != null)
                OutlinedButton.icon(
                  onPressed: _busy ? null : () => _rollback(journal),
                  style: OutlinedButton.styleFrom(foregroundColor: c.bad),
                  icon: const Icon(Icons.undo_rounded, size: 18),
                  label: Text('Rollback · Journal #$journal'),
                ),
            ]),
          ),
      ],
    );
  }
}

class _Change extends StatelessWidget {
  final Map<String, dynamic> change;
  const _Change({required this.change});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final before = change['before'] is Map ? (change['before'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final after = change['after'] is Map ? (change['after'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final keys = {...before.keys, ...after.keys}.toList();
    String show(Map m, String k) => !m.containsKey(k) ? '(absent)' : (m[k] == null ? '(null)' : _s(m[k]));
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('${_s(change['kind']).toUpperCase()} · ${_s(change['label'])}', style: context.tt.labelMedium?.copyWith(fontWeight: FontWeight.w600)),
        const SizedBox(height: 4),
        CopilotTable(head: const ['Field', 'Before', 'After'], rows: [for (final k in keys) [k, show(before, k), show(after, k)]]),
        if (change['kind'] == 'create')
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text('The database assigns the new record ID on execution. The exact ID is saved for rollback.', style: context.tt.bodySmall?.copyWith(color: c.mute)),
          ),
      ]),
    );
  }
}

class _Shell extends StatelessWidget {
  final IconData icon;
  final String title;
  final String subtitle;
  final Widget? trailing;
  final List<Widget> children;
  const _Shell({required this.icon, required this.title, required this.subtitle, this.trailing, required this.children});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Container(
      margin: const EdgeInsets.only(top: 10),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: c.paper,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: c.line),
        boxShadow: [BoxShadow(color: Colors.black.withValues(alpha: 0.04), blurRadius: 12, offset: const Offset(0, 4))],
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Container(
            width: 28,
            height: 28,
            decoration: BoxDecoration(color: c.peach, borderRadius: BorderRadius.circular(8)),
            child: Icon(icon, size: 16, color: c.rust),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: context.tt.titleSmall),
              if (subtitle.isNotEmpty) Text(subtitle, style: context.tt.bodySmall?.copyWith(color: c.mute)),
            ]),
          ),
          if (trailing != null) trailing!,
        ]),
        const SizedBox(height: 6),
        ...children,
      ]),
    );
  }
}
