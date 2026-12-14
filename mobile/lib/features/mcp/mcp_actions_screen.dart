import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../fix_chat/changes_screen.dart';
import '../shared/ops_ui.dart';
import 'mcp_api.dart';

const _states = {'done': 'Done', 'undone': 'Undone', 'failed': 'Failed', 'unknown': 'No answer', 'running': 'Running'};

SdTone _tone(String s) => switch (s) {
      'done' => SdTone.ok,
      'failed' => SdTone.bad,
      'unknown' || 'running' => SdTone.warn,
      _ => SdTone.neutral,
    };

String _when(String iso) {
  final t = DateTime.tryParse(iso)?.toLocal();
  if (t == null) return '';
  String two(int n) => n.toString().padLeft(2, '0');
  return '${t.day}/${t.month} ${two(t.hour)}:${two(t.minute)}';
}

/// The changes Sahdev AI made through MCP connectors (Ops Copilot and the fix chat), kept in Sahdev Cloud for
/// 48 hours with Undo and Redo, newest first. A fix-chat change is also in Changes, where it is undone.
class McpActionsScreen extends StatefulWidget {
  const McpActionsScreen({super.key});

  @override
  State<McpActionsScreen> createState() => _McpActionsScreenState();
}

class _McpActionsScreenState extends State<McpActionsScreen> {
  List<Map<String, dynamic>>? _actions;
  int _hours = 48;
  String? _error;
  int _busy = 0;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await McpApi.actions(context);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load the AI changes.');
      if (res.success) {
        _actions = ((res.data?['actions'] as List?) ?? const []).map((a) => Map<String, dynamic>.from(a as Map)).toList();
        _hours = (res.data?['keep_hours'] as num?)?.toInt() ?? 48;
      }
    });
  }

  Future<void> _again(Map<String, dynamic> a, String op) async {
    final ok = await confirmChange(context,
        title: op == 'undo' ? 'Undo this change?' : 'Make this change again?',
        message: '${a['tool']} on ${a['connection'] ?? 'the account'}.\n\n'
            '${op == 'undo' ? 'Sahdev puts back what was there before. If it was changed again outside Sahdev since, Sahdev stops instead of overwriting that.' : 'Sahdev runs the same change again.'}',
        confirmLabel: op == 'undo' ? 'Undo' : 'Redo');
    if (!ok || !mounted) return;
    setState(() => _busy = (a['id'] as num).toInt());
    final res = await McpApi.again(context, a, op);
    if (!mounted) return;
    setState(() => _busy = 0);
    showSdSnack(context, res.success ? '${res.data?['message'] ?? 'Done.'}' : (res.message ?? 'Sahdev could not do that.'), error: !res.success);
    if (res.success) _load();
  }

  @override
  Widget build(BuildContext context) {
    final list = _actions;
    return Scaffold(
      appBar: AppBar(title: const Text('AI changes')),
      body: list == null
          ? (_error != null ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load) : const SdLoadingList())
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(padding: const EdgeInsets.fromLTRB(16, 8, 16, 24), physics: const AlwaysScrollableScrollPhysics(), children: [
                Text('What Sahdev AI changed through MCP connectors in the last $_hours hours. Undo goes newest first on each account.',
                    style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                const SizedBox(height: 12),
                if (list.isEmpty) const OpsMessage('Nothing yet.'),
                for (final a in list)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 10),
                    child: SdPanel(
                      key: Key('mcp-action-${a['id']}'),
                      title: '${a['tool']}',
                      trailing: SdPill(_states['${a['status']}'] ?? '${a['status']}', tone: _tone('${a['status']}')),
                      padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
                      children: [
                        Text([a['connection'], _when('${a['at'] ?? ''}'), a['by']].where((v) => v != null && '$v'.isNotEmpty).join(' · '),
                            style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                        const SizedBox(height: 4),
                        if (((a['fields'] as List?) ?? const []).isNotEmpty)
                          Text('Inputs: ${(a['fields'] as List).join(', ')}', style: SdText.mono(context)),
                        if ('${a['error'] ?? ''}'.isNotEmpty)
                          Padding(padding: const EdgeInsets.only(top: 6), child: Text('${a['error']}', style: TextStyle(color: context.sd.bad))),
                        const SizedBox(height: 8),
                        if (a['whmcs_history'] == true)
                          Align(
                            alignment: Alignment.centerLeft,
                            child: TextButton(
                              onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ChangesScreen())),
                              child: const Text('Made in the fix chat: undo it under Changes'),
                            ),
                          )
                        else
                          Wrap(spacing: 8, children: [
                            if (a['can_undo'] == true)
                              OutlinedButton(onPressed: _busy != 0 ? null : () => _again(a, 'undo'), child: const Text('Undo')),
                            if (a['can_redo'] == true)
                              OutlinedButton(onPressed: _busy != 0 ? null : () => _again(a, 'redo'), child: const Text('Redo')),
                            if (a['status'] == 'done' && a['reversible'] != true)
                              const SdPill('Cannot be undone', tone: SdTone.bad),
                          ]),
                        if ('${a['status']}' == 'unknown')
                          Text('The panel did not answer: the change may or may not have happened. Check the panel.',
                              style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                      ],
                    ),
                  ),
              ]),
            ),
    );
  }
}
