import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../fix_chat/fix_cards.dart';
import '../shared/ops_ui.dart';
import 'mcp_api.dart';

const _states = {'done': 'Done', 'undone': 'Undone', 'failed': 'Failed', 'unknown': 'No answer', 'running': 'Running'};

SdTone _tone(String s) => switch (s) {
      'done' => SdTone.ok,
      'failed' => SdTone.bad,
      'unknown' || 'running' => SdTone.warn,
      _ => SdTone.neutral,
    };

/// One change Sahdev AI made through an MCP connector (Ops Copilot), as a row of the Changes list. Kept in Sahdev
/// Cloud for 48 hours with Undo and Redo, newest first on each account.
class McpActionCard extends StatefulWidget {
  final Map<String, dynamic> action;
  final VoidCallback onChanged;

  const McpActionCard({super.key, required this.action, required this.onChanged});

  @override
  State<McpActionCard> createState() => _McpActionCardState();
}

class _McpActionCardState extends State<McpActionCard> {
  bool _busy = false;

  Future<void> _again(String op) async {
    final a = widget.action;
    final ok = await confirmChange(context,
        title: op == 'undo' ? 'Undo this change?' : 'Make this change again?',
        message: '${a['tool']} on ${a['connection'] ?? 'the account'}.\n\n'
            '${op == 'undo' ? 'Sahdev puts back what was there before. If it was changed again outside Sahdev since, Sahdev stops instead of overwriting that.' : 'Sahdev runs the same change again.'}',
        confirmLabel: op == 'undo' ? 'Undo' : 'Redo');
    if (!ok || !mounted) return;
    setState(() => _busy = true);
    final res = await McpApi.again(context, a, op);
    if (!mounted) return;
    setState(() => _busy = false);
    showSdSnack(context, res.success ? '${res.data?['message'] ?? 'Done.'}' : (res.message ?? 'Sahdev could not do that.'), error: !res.success);
    if (res.success) widget.onChanged();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final a = widget.action;
    final status = '${a['status']}';
    final small = context.tt.bodySmall!.copyWith(color: c.mute);
    final fields = (a['fields'] as List?) ?? const [];
    Widget gap(Widget child, [double top = 4]) => Padding(padding: EdgeInsets.only(top: top), child: child);
    return Padding(
      key: Key('mcp-action-${a['id']}'),
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Padding(padding: const EdgeInsets.only(top: 2), child: Icon(Icons.auto_fix_high_outlined, size: 18, color: c.mute)),
          const SizedBox(width: 8),
          Expanded(child: Text('${a['tool']}', style: context.tt.titleSmall)),
          const SizedBox(width: 8),
          SdPill(_states[status] ?? status, tone: _tone(status)),
        ]),
        if ('${a['connection'] ?? ''}'.isNotEmpty) gap(Text('${a['connection']}', style: SdText.mono(context))),
        if (fields.isNotEmpty) gap(Text('Inputs: ${fields.join(', ')}', style: SdText.mono(context))),
        gap(Text([a['by'], fixTime(a['at'])].where((v) => v != null && '$v'.isNotEmpty).join(' · '), style: small)),
        if ('${a['error'] ?? ''}'.isNotEmpty) gap(Text('${a['error']}', style: TextStyle(color: c.bad)), 6),
        if (status == 'unknown') gap(Text('The panel did not answer: the change may or may not have happened. Check the panel.', style: small)),
        if (status == 'done' && a['reversible'] != true) gap(const SdPill('Cannot be undone', tone: SdTone.bad), 8),
        if (a['can_undo'] == true || a['can_redo'] == true)
          gap(
            Row(children: [
              Expanded(child: Text(a['can_undo'] == true ? 'Can be undone until ${fixTime(a['until'])}' : '', style: small)),
              if (a['can_undo'] == true)
                OutlinedButton.icon(onPressed: _busy ? null : () => _again('undo'), icon: const Icon(Icons.undo, size: 18), label: const Text('Undo')),
              if (a['can_redo'] == true)
                OutlinedButton.icon(onPressed: _busy ? null : () => _again('redo'), icon: const Icon(Icons.redo, size: 18), label: const Text('Redo')),
            ]),
            8,
          ),
      ]),
    );
  }
}
