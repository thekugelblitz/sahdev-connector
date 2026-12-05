import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../domains/domain_detail_screen.dart';
import '../shared/ops_ui.dart';
import 'domain_watch_api.dart';
import 'domain_watch_screen.dart';

String _s(Object? v) => v == null ? '' : '$v';

/// One domain renewal watch entry: what Sahdev saw, the status switch, a note, and the explicit actions
/// (retry at the registrar, sync, open a ticket to the client). [meta] is the list answer (permissions, departments).
class DomainWatchDetailScreen extends StatefulWidget {
  final Map<String, dynamic> entry;
  final Map<String, dynamic> meta;
  const DomainWatchDetailScreen({super.key, required this.entry, required this.meta});

  @override
  State<DomainWatchDetailScreen> createState() => _DomainWatchDetailScreenState();
}

class _DomainWatchDetailScreenState extends State<DomainWatchDetailScreen> {
  late Map<String, dynamic> _e = widget.entry;
  final _note = TextEditingController();
  bool _busy = false;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _act(String op, [Map<String, String> fields = const {}]) async {
    setState(() => _busy = true);
    final res = await DomainWatchApi.act(context, _e['id'] as int, op, fields);
    if (!mounted) return;
    final entry = res.data?['entry'];
    setState(() {
      _busy = false;
      if (entry is Map) _e = entry.cast<String, dynamic>();
    });
    if (res.success && (op == 'status' || op == 'note')) _note.clear();
    showOpsSnack(context, res.success ? _s(res.data?['message']).isEmpty ? 'Done.' : _s(res.data?['message']) : (res.message ?? 'That did not work.'));
  }

  Future<void> _retry(String op) async {
    final ok = await confirmChange(
      context,
      title: op == 'register' ? 'Register ${_e['domain']} now?' : 'Renew ${_e['domain']} now?',
      message: 'WHMCS sends this to the registrar right away. It uses your registrar balance, so top it up first if it ran out.',
      confirmLabel: op == 'register' ? 'Register' : 'Renew',
      destructive: true,
    );
    if (ok && mounted) _act(op);
  }

  Future<void> _ticket() async {
    final departments = ((widget.meta['departments'] as List?) ?? const []).cast<Map<String, dynamic>>();
    final draft = (_e['ticket_draft'] as Map?)?.cast<String, dynamic>() ?? const {};
    final subject = TextEditingController(text: _s(draft['subject']));
    final message = TextEditingController(text: _s(draft['message']));
    var dept = departments.isEmpty ? '' : '${departments.first['id']}';
    final ok = await confirmChange(
      context,
      title: 'Open a ticket to the client',
      message: 'The client gets this as a new ticket from your team.',
      confirmLabel: 'Open ticket',
      extra: (ctx, setState) => Column(mainAxisSize: MainAxisSize.min, children: [
        DropdownButtonFormField<String>(
          key: const Key('dw-ticket-dept'),
          initialValue: dept,
          decoration: const InputDecoration(labelText: 'Department'),
          items: [for (final d in departments) DropdownMenuItem(value: '${d['id']}', child: Text(_s(d['name'])))],
          onChanged: (v) => setState(() => dept = v ?? dept),
        ),
        const SizedBox(height: 8),
        TextField(controller: subject, decoration: const InputDecoration(labelText: 'Subject')),
        const SizedBox(height: 8),
        TextField(controller: message, minLines: 3, maxLines: 8, decoration: const InputDecoration(labelText: 'Message')),
      ]),
    );
    // The controllers are not disposed here: the dialog's closing animation still reads them.
    if (ok && mounted) await _act('ticket', {'deptid': dept, 'subject': subject.text, 'message': message.text});
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final e = _e;
    final ev = (e['evidence'] as Map?)?.cast<String, dynamic>() ?? const {};
    final labels = (widget.meta['statuses'] as Map?)?.cast<String, dynamic>() ?? const {'investigate': 'Investigate', 'false_positive': 'False positive', 'resolved': 'Resolved'};
    final canRegistrar = widget.meta['can_registrar'] == true;
    final canTicket = widget.meta['can_ticket'] == true && ((widget.meta['departments'] as List?)?.isNotEmpty ?? false);
    final retry = {'register': 'register', 'renew': 'renew'}[_s(e['kind'])];
    final history = ((e['history'] as List?) ?? const []).cast<Map>();
    final registry = _s(ev['registry']);

    return Scaffold(
      appBar: AppBar(title: Text(_s(e['domain']))),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 12, 16, 32), children: [
        Wrap(spacing: 8, runSpacing: 6, children: [
          SdPill(_s(e['status_label']), tone: domainWatchTone(_s(e['status'])), large: true),
          SdPill(e['problem_now'] == true ? 'Still seen at the last check' : 'Looks right at the last check',
              tone: e['problem_now'] == true ? SdTone.warn : SdTone.ok, dot: false, large: true),
        ]),
        const SizedBox(height: 12),
        SdPanel(title: _s(e['reason_label']), children: [
          SdKV('Client', _s(e['client_name'])),
          SdKV('Paid', '${_s(e['kind'])} · invoice #${_s(e['invoice_id'])}${ev['paid_at'] != null ? ' · ${ev['paid_at']}' : ''}'),
          SdKV('WHMCS status', _s(ev['whmcs_status'])),
          SdKV('WHMCS expiry', _s(ev['whmcs_expiry']).isEmpty ? 'not set' : _s(ev['whmcs_expiry']), mono: true),
          SdKV('Next due', _s(ev['next_due']), mono: true),
          if (registry.isNotEmpty)
            SdKV('Registry', '${registry.toUpperCase()}: ${_s(ev['registry_code']) == '404' ? 'not registered' : 'expires ${_s(ev['registry_expiry']).isEmpty ? 'unknown' : ev['registry_expiry']}'}'),
          if (_s(ev['registrar']).isNotEmpty) SdKV('Registrar', _s(ev['registrar'])),
          if (_s(ev['registrar_message']).isNotEmpty) SdKV('Registrar said', _s(ev['registrar_message'])),
        ]),
        if (_s(e['note']).isNotEmpty) ...[
          const SizedBox(height: 12),
          SdPanel(title: 'Note', children: [Padding(padding: const EdgeInsets.all(16), child: Text(_s(e['note'])))]),
        ],
        const SizedBox(height: 16),
        const SdSectionTitle('Status'),
        TextField(
          key: const Key('dw-note'),
          controller: _note,
          maxLength: 2000,
          decoration: const InputDecoration(labelText: 'Note (optional): what you found or did'),
        ),
        Wrap(spacing: 8, runSpacing: 8, children: [
          for (final s in const ['investigate', 'false_positive', 'resolved'])
            e['status'] == s
                ? FilledButton(onPressed: null, child: Text('${labels[s] ?? s}'))
                : OutlinedButton(
                    onPressed: _busy ? null : () => _act('status', {'status': s, 'note': _note.text}),
                    child: Text('${labels[s] ?? s}'),
                  ),
          TextButton(
            onPressed: _busy ? null : () => _note.text.trim().isEmpty ? showOpsSnack(context, 'Write a note first.') : _act('note', {'note': _note.text}),
            child: const Text('Save note only'),
          ),
        ]),
        const SizedBox(height: 16),
        const SdSectionTitle('Actions'),
        Wrap(spacing: 8, runSpacing: 8, children: [
          OutlinedButton.icon(
            icon: const Icon(Icons.language),
            label: const Text('Open domain'),
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => DomainDetailScreen(domainId: e['domain_id'] as int))),
          ),
          if (canRegistrar && retry != null)
            FilledButton.icon(
              style: FilledButton.styleFrom(backgroundColor: c.bad, foregroundColor: c.onBad),
              icon: const Icon(Icons.replay),
              label: Text(retry == 'register' ? 'Retry register' : 'Retry renew'),
              onPressed: _busy ? null : () => _retry(retry),
            ),
          if (canRegistrar)
            OutlinedButton.icon(icon: const Icon(Icons.sync), label: const Text('Sync from registrar'), onPressed: _busy ? null : () => _act('sync')),
          if (canTicket)
            OutlinedButton.icon(icon: const Icon(Icons.support_agent), label: const Text('Ticket to client'), onPressed: _busy ? null : _ticket),
        ]),
        if (history.isNotEmpty) ...[
          const SizedBox(height: 16),
          const SdSectionTitle('History'),
          SdPanel(divided: true, children: [
            for (final h in history)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(_s(h['what'])),
                  Text('${_s(h['at'])} · ${_s(h['by'])}', style: SdText.mono(context, size: 11)),
                ]),
              ),
          ]),
        ],
      ]),
    );
  }
}
