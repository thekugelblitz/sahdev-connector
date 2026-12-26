import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../fix_chat/changes_screen.dart';
import '../shared/ops_ui.dart';
import 'mcp_api.dart';

const _switchOrder = ['mcp_tools_enabled', 'mcp_tools_copilot', 'mcp_tools_fix_chat', 'mcp_tools_changes'];

List<String> _patterns(String text) => text.split(RegExp(r'[\s,]+')).map((p) => p.trim()).where((p) => p.isNotEmpty).toList();

/// MCP connectors: the same settings as WHMCS > MCP connectors and Sahdev Cloud's portal. Each WHMCS cPanel
/// server on or off, Safe (looks only) or Full (may change things), which staff roles may use it, and a block
/// template; the templates themselves; and how long an account's key lives.
class McpScreen extends StatefulWidget {
  const McpScreen({super.key});

  @override
  State<McpScreen> createState() => _McpScreenState();
}

class _McpScreenState extends State<McpScreen> {
  Map<String, dynamic>? _data;
  String? _error;
  bool _loading = false;
  bool _saving = false;
  bool _dirty = false;

  final Map<String, bool> _switches = {};
  int _hours = 2;
  List<Map<String, dynamic>> _servers = [];
  List<Map<String, dynamic>> _templates = [];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  void _take(Map<String, dynamic> d) {
    _data = d;
    final sw = (d['switches'] as Map?)?.cast<String, dynamic>() ?? const {};
    for (final k in _switchOrder) {
      _switches[k] = sw[k] == true;
    }
    _hours = (d['token_hours'] as num?)?.toInt() ?? 2;
    _servers = ((d['servers'] as List?) ?? const []).map((s) => Map<String, dynamic>.from(s as Map)).toList();
    _templates = ((d['templates'] as List?) ?? const []).map((t) => Map<String, dynamic>.from(t as Map)).toList();
    _dirty = false;
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    final res = await McpApi.settings(context);
    if (!mounted) return;
    setState(() {
      _loading = false;
      _error = res.success ? null : (res.message ?? 'Could not load MCP connectors.');
      if (res.success && res.data != null) _take(res.data!);
    });
  }

  Future<void> _save() async {
    setState(() => _saving = true);
    final res = await McpApi.save(context, {
      'switches': _switches,
      'token_hours': _hours,
      'servers': [
        for (final s in _servers) {'id': s['id'], 'enabled': s['enabled'] == true, 'mode': s['mode'] ?? 'safe', 'roles': s['roles'] ?? [], 'template': s['template'] ?? ''}
      ],
      'templates': _templates,
    });
    if (!mounted) return;
    setState(() {
      _saving = false;
      if (res.success && res.data != null) _take(res.data!);
    });
    showSdSnack(context, res.success ? '${res.data?['message'] ?? 'Saved.'}' : (res.message ?? 'Could not save.'), error: !res.success);
  }

  void _change(VoidCallback f) => setState(() {
        f();
        _dirty = true;
      });

  Future<void> _editTemplate(int? index) async {
    final t = index == null ? <String, dynamic>{'key': '', 'name': '', 'looks_only': false, 'ready': false, 'allow': [], 'block': []} : _templates[index];
    final name = TextEditingController(text: '${t['name'] ?? ''}');
    final allow = TextEditingController(text: ((t['allow'] as List?) ?? const []).join('\n'));
    final block = TextEditingController(text: ((t['block'] as List?) ?? const []).join('\n'));
    var looksOnly = t['looks_only'] == true;
    final saved = await showSdSheet<bool>(context,
        expand: true,
        builder: (ctx) => StatefulBuilder(
              builder: (ctx, set) => ListView(padding: const EdgeInsets.all(16), children: [
                Text(index == null ? 'New block template' : 'Block template', style: ctx.tt.titleMedium),
                const SizedBox(height: 12),
                TextField(key: const Key('mcp-template-name'), controller: name, decoration: const InputDecoration(labelText: 'Name')),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Looks only'),
                  subtitle: const Text('Servers with this template stay in Safe mode.'),
                  value: looksOnly,
                  onChanged: (v) => set(() => looksOnly = v),
                ),
                TextField(
                  key: const Key('mcp-template-allow'),
                  controller: allow,
                  minLines: 2,
                  maxLines: 6,
                  style: SdText.mono(ctx),
                  decoration: const InputDecoration(labelText: 'Only these tools (empty: all)', helperText: 'One per line. * matches anything, e.g. cpanel_email_*'),
                ),
                const SizedBox(height: 12),
                TextField(
                  key: const Key('mcp-template-block'),
                  controller: block,
                  minLines: 2,
                  maxLines: 6,
                  style: SdText.mono(ctx),
                  decoration: const InputDecoration(labelText: 'Never these tools', helperText: 'Wins over "Only these", e.g. *delete*'),
                ),
                const SizedBox(height: 16),
                FilledButton(
                  onPressed: () => name.text.trim().isEmpty ? showSdSnack(ctx, 'Give the template a name.', error: true) : Navigator.of(ctx).pop(true),
                  child: const Text('Done'),
                ),
              ]),
            ));
    if (saved != true || !mounted) return;
    _change(() {
      final next = {...t, 'name': name.text.trim(), 'looks_only': looksOnly, 'allow': _patterns(allow.text), 'block': _patterns(block.text)};
      if (index == null) {
        _templates.add(next);
      } else {
        _templates[index] = next;
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final labels = (_data?['switch_labels'] as Map?)?.cast<String, dynamic>() ?? const {};
    final roles = ((_data?['roles'] as List?) ?? const []).map((r) => Map<String, dynamic>.from(r as Map)).toList();
    final blocked = ((_data?['always_blocked'] as List?) ?? const []).join(', ');
    return Scaffold(
      appBar: AppBar(title: const Text('MCP connectors'), actions: [
        IconButton(
          tooltip: 'Changes',
          icon: const Icon(Icons.history),
          onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ChangesScreen())),
        ),
      ]),
      floatingActionButton: _dirty
          ? FloatingActionButton.extended(
              key: const Key('mcp-save'),
              onPressed: _saving ? null : _save,
              icon: const Icon(Icons.check),
              label: Text(_saving ? 'Saving…' : 'Save'),
            )
          : null,
      body: _data == null
          ? (_error != null ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load) : const SdLoadingList())
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(padding: const EdgeInsets.fromLTRB(16, 8, 16, 96), physics: const AlwaysScrollableScrollPhysics(), children: [
                Text(
                    'Sahdev AI works only in the hosting account of the ticket, client or service you are on. For each account WHMCS makes a cPanel key '
                    'that stops working by itself after $_hours hour${_hours == 1 ? '' : 's'}.',
                    style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                const SdSectionTitle('Switches'),
                SdPanel(children: [
                  for (final k in _switchOrder)
                    SwitchListTile(
                      key: Key('mcp-switch-$k'),
                      title: Text('${(labels[k] as Map?)?['label'] ?? k}'),
                      subtitle: Text('${(labels[k] as Map?)?['help'] ?? ''}'),
                      value: _switches[k] ?? false,
                      onChanged: _loading ? null : (v) => _change(() => _switches[k] = v),
                    ),
                  ListTile(
                    title: const Text('Hours an account key lives'),
                    subtitle: const Text('1 to 24. Sahdev makes a new key when it needs the account again.'),
                    trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                      IconButton(icon: const Icon(Icons.remove), onPressed: _hours > 1 ? () => _change(() => _hours--) : null),
                      Text('$_hours', style: context.tt.titleMedium),
                      IconButton(icon: const Icon(Icons.add), onPressed: _hours < 24 ? () => _change(() => _hours++) : null),
                    ]),
                  ),
                ]),
                const SdSectionTitle('Servers'),
                if (_servers.isEmpty) const OpsMessage('This WHMCS has no active cPanel servers.'),
                for (final s in _servers)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 10),
                    child: SdPanel(
                      key: Key('mcp-server-${s['id']}'),
                      title: '${s['name']}',
                      trailing: Switch(value: s['enabled'] == true, onChanged: (v) => _change(() => s['enabled'] = v)),
                      padding: const EdgeInsets.fromLTRB(16, 10, 16, 14),
                      children: [
                        Text('${s['hostname'] ?? ''}', style: SdText.mono(context)),
                        const SizedBox(height: 8),
                        if (s['enabled'] == true) ...[
                          SegmentedButton<String>(
                            segments: const [
                              ButtonSegment(value: 'safe', label: Text('Safe: looks only')),
                              ButtonSegment(value: 'full', label: Text('Full: may change')),
                            ],
                            selected: {'${s['mode'] ?? 'safe'}'},
                            onSelectionChanged: (v) => _change(() => s['mode'] = v.first),
                          ),
                          const SizedBox(height: 10),
                          Text('Staff roles (none ticked: all)', style: context.tt.labelMedium),
                          Wrap(spacing: 6, runSpacing: 6, children: [
                            for (final r in roles)
                              FilterChip(
                                label: Text('${r['name']}'),
                                selected: ((s['roles'] as List?) ?? const []).contains(r['id']),
                                onSelected: (on) => _change(() {
                                  final list = List<dynamic>.from((s['roles'] as List?) ?? const []);
                                  on ? list.add(r['id']) : list.remove(r['id']);
                                  s['roles'] = list;
                                }),
                              ),
                          ]),
                          const SizedBox(height: 10),
                          DropdownButtonFormField<String>(
                            initialValue: '${s['template'] ?? ''}',
                            decoration: const InputDecoration(labelText: 'Block template'),
                            items: [
                              const DropdownMenuItem(value: '', child: Text('None')),
                              // A template added here has no key until it is saved: it can be chosen after Save.
                              for (final t in _templates.where((t) => '${t['key'] ?? ''}'.isNotEmpty))
                                DropdownMenuItem(value: '${t['key']}', child: Text('${t['name']}')),
                            ],
                            onChanged: (v) => _change(() => s['template'] = v ?? ''),
                          ),
                        ] else
                          Text('Off: Sahdev AI does not use this server.', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                      ],
                    ),
                  ),
                SdSectionTitle('Block templates',
                    trailing: TextButton.icon(onPressed: () => _editTemplate(null), icon: const Icon(Icons.add), label: const Text('Add'))),
                for (var i = 0; i < _templates.length; i++)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 10),
                    child: SdPanel(
                      title: '${_templates[i]['name']}',
                      padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
                      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                        IconButton(tooltip: 'Edit', icon: const Icon(Icons.edit_outlined), onPressed: () => _editTemplate(i)),
                        if (_templates[i]['ready'] != true)
                          IconButton(
                              tooltip: 'Delete', icon: const Icon(Icons.delete_outline), onPressed: () => _change(() => _templates.removeAt(i))),
                      ]),
                      children: [
                        Text(
                            [
                              if (_templates[i]['ready'] == true) 'Ready-made',
                              if (_templates[i]['looks_only'] == true) 'Looks only',
                              if (((_templates[i]['allow'] as List?) ?? const []).isNotEmpty) 'Only: ${(_templates[i]['allow'] as List).join(', ')}',
                              if (((_templates[i]['block'] as List?) ?? const []).isNotEmpty) 'Never: ${(_templates[i]['block'] as List).join(', ')}',
                            ].join(' · '),
                            style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                      ],
                    ),
                  ),
                if (blocked.isNotEmpty)
                  Padding(
                    padding: const EdgeInsets.only(top: 8),
                    child: Text('Always blocked, whatever the template: $blocked', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                  ),
              ]),
            ),
    );
  }
}
