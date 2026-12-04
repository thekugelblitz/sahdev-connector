import 'package:material_ui/material_ui.dart';

import '../../ui/record_links.dart';
import '../../ui/sd_ui.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';
import 'incidents_api.dart';
import 'incidents_ui.dart';

/// One incident, as on the WHMCS Incident Center page: what Sahdev found, who is on it, linked tickets,
/// the timeline, and the actions that fit its state. Every change asks first and says what happened.
class IncidentDetailScreen extends StatefulWidget {
  final int incidentId;

  const IncidentDetailScreen({super.key, required this.incidentId});

  @override
  State<IncidentDetailScreen> createState() => _IncidentDetailScreenState();
}

class _IncidentDetailScreenState extends State<IncidentDetailScreen> {
  final _text = TextEditingController();
  final _extra = TextEditingController();
  Map<String, dynamic>? _data;
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _text.dispose();
    _extra.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final res = await IncidentsApi.detail(context, widget.incidentId);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load the incident.');
      if (res.success) _data = res.data;
    });
  }

  Map<String, dynamic> get _inc => (_data!['incident'] as Map).cast<String, dynamic>();
  List<Map<String, dynamic>> _list(String key) => ((_data?[key] as List?) ?? const []).cast<Map<String, dynamic>>();
  List<String> get _actions => ((_data?['actions'] as List?) ?? const []).cast<String>();
  String get _num => '${_inc['number']}';

  Future<void> _run(Future<OpsResult> Function() call) async {
    setState(() => _busy = true);
    final res = await call();
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (res.success && res.data?['incident'] != null) _data = res.data;
    });
    showOpsSnack(context, res.success ? (res.data?['message'] as String? ?? 'Done.') : (res.message ?? 'That did not work.'));
    if (res.success && res.data?['incident'] == null) _load();
  }

  Future<void> _simple(String op, {required String title, required String message, required String confirm, bool destructive = false}) async {
    final ok = await confirmChange(context, title: title, message: message, confirmLabel: confirm, destructive: destructive);
    if (ok && mounted) await _run(() => IncidentsApi.act(context, widget.incidentId, op));
  }

  Future<void> _note() async {
    _text.clear();
    final ok = await confirmChange(
      context,
      title: 'Add a note to $_num',
      message: 'Staff see the note on the timeline. Customers never see it.',
      confirmLabel: 'Add note',
      extra: (ctx, setState) => TextField(key: const Key('incident-note'), controller: _text, minLines: 2, maxLines: 5, maxLength: 500, decoration: const InputDecoration(hintText: 'What did you find or do?')),
    );
    if (ok && mounted && _text.text.trim().isNotEmpty) await _run(() => IncidentsApi.act(context, widget.incidentId, 'note', {'text': _text.text.trim()}));
  }

  Future<void> _invite() async {
    final staff = _list('staff');
    if (staff.isEmpty) {
      showOpsSnack(context, 'No other admin can handle incidents.');
      return;
    }
    final picked = <int>{};
    _text.clear();
    final ok = await confirmChange(
      context,
      title: 'Ask for help on $_num',
      message: 'The admins you pick get an alert on their phone and in WHMCS.',
      confirmLabel: 'Send alert',
      extra: (ctx, setState) => Column(mainAxisSize: MainAxisSize.min, children: [
        for (final s in staff)
          CheckboxListTile(
            key: Key('incident-invite-${s['admin_id']}'),
            contentPadding: EdgeInsets.zero,
            dense: true,
            value: picked.contains(s['admin_id']),
            title: Text('${s['name']}'),
            onChanged: (v) => setState(() => v == true ? picked.add(s['admin_id'] as int) : picked.remove(s['admin_id'])),
          ),
        TextField(controller: _text, maxLength: 500, decoration: const InputDecoration(hintText: 'What do you need? (optional)')),
      ]),
    );
    if (!ok || !mounted) return;
    if (picked.isEmpty) {
      showOpsSnack(context, 'Pick at least one admin.');
      return;
    }
    await _run(() => IncidentsApi.act(context, widget.incidentId, 'invite', {'admin_ids': picked.join(','), 'message': _text.text.trim()}));
  }

  Future<void> _status() async {
    final statuses = _list('statuses');
    var chosen = '${_inc['status']}';
    _text.clear();
    final ok = await confirmChange(
      context,
      title: 'Change the status of $_num',
      message: 'Linked status page entries follow the new status.',
      confirmLabel: 'Change status',
      extra: (ctx, setState) => Column(mainAxisSize: MainAxisSize.min, children: [
        RadioGroup<String>(
          groupValue: chosen,
          onChanged: (v) => setState(() => chosen = v ?? chosen),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            for (final s in statuses)
              RadioListTile<String>(contentPadding: EdgeInsets.zero, dense: true, value: '${s['value']}', title: Text('${s['label']}')),
          ]),
        ),
        TextField(controller: _text, maxLength: 500, decoration: const InputDecoration(hintText: 'Note (optional)')),
      ]),
    );
    if (ok && mounted && chosen != _inc['status']) {
      await _run(() => IncidentsApi.act(context, widget.incidentId, 'status', {'status': chosen, 'note': _text.text.trim()}));
    }
  }

  Future<void> _falsePositive() async {
    final rules = _list('rule_options');
    var rule = '';
    _text.clear();
    _extra.clear();
    final ok = await confirmChange(
      context,
      title: 'Close $_num as a false positive?',
      message: 'It closes as not a real problem. You can also stop this check from raising it again.',
      confirmLabel: 'Close as false positive',
      destructive: true,
      extra: (ctx, setState) {
        final needsLimit = rules.any((r) => r['value'] == rule && r['needs_threshold'] == true);
        return Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(key: const Key('incident-fp-reason'), controller: _text, maxLength: 500, decoration: const InputDecoration(hintText: 'Why is it not real?')),
          if (rules.isNotEmpty)
            DropdownButtonFormField<String>(
              initialValue: rule,
              isExpanded: true,
              items: [
                const DropdownMenuItem(value: '', child: Text('Keep the monitoring rules')),
                for (final r in rules) DropdownMenuItem(value: '${r['value']}', child: Text('${r['label']}', overflow: TextOverflow.ellipsis)),
              ],
              onChanged: (v) => setState(() => rule = v ?? ''),
            ),
          if (needsLimit)
            TextField(controller: _extra, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(hintText: 'New limit, for example 97')),
        ]);
      },
    );
    if (ok && mounted) {
      await _run(() => IncidentsApi.act(context, widget.incidentId, 'false_positive', {'reason': _text.text.trim(), 'rule': rule, 'threshold': _extra.text.trim()}));
    }
  }

  Future<void> _ticket(String op, Map<String, dynamic>? t) async {
    String ref = t == null ? '' : '${t['ticket_id']}';
    if (t == null) {
      _text.clear();
      final ok = await confirmChange(
        context,
        title: 'Link a ticket to $_num',
        message: 'Type the ticket number, as WHMCS shows it.',
        confirmLabel: 'Link ticket',
        extra: (ctx, setState) => TextField(key: const Key('incident-ticket-ref'), controller: _text, decoration: const InputDecoration(hintText: 'Ticket number')),
      );
      if (!ok || !mounted || _text.text.trim().isEmpty) return;
      ref = _text.text.trim();
    } else {
      final link = op == 'link';
      final ok = await confirmChange(
        context,
        title: link ? 'Link this ticket?' : (t['state'] == 'suggested' ? 'Not related?' : 'Remove this ticket?'),
        message: link
            ? '"${t['subject']}" joins $_num and gets its updates.'
            : '"${t['subject']}" leaves $_num. Sahdev will not link it again by itself.',
        confirmLabel: link ? 'Link' : (t['state'] == 'suggested' ? 'Not related' : 'Remove'),
      );
      if (!ok || !mounted) return;
    }
    await _run(() => IncidentsApi.act(context, widget.incidentId, op, {'ticket': ref}));
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(_data == null ? 'Incident' : _num, style: _data == null ? null : SdText.mono(context, size: 16, color: context.sd.fg))),
      body: _data == null
          ? (_error != null
              ? SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'The incident did not load', message: _error, actionLabel: 'Try again', onAction: _load)
              : const SdLoadingList())
          : RefreshIndicator(onRefresh: _load, child: _body()),
    );
  }

  Widget _body() {
    final c = context.sd;
    final i = _inc;
    final a = _actions;
    final checks = _list('checks');
    final people = _list('people');
    final tickets = _list('tickets');
    final linked = tickets.where((t) => t['state'] == 'linked').toList();
    final maybe = tickets.where((t) => t['state'] == 'suggested').toList();
    final timeline = _list('timeline');
    final lead = '${i['lead_name'] ?? ''}';
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
      children: [
        if (_busy) const LinearProgressIndicator(minHeight: 2),
        SdPanel(children: [
          Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Wrap(spacing: 8, runSpacing: 6, children: [
                SdPill('${i['label']}', tone: incidentTone('${i['label']}'), large: true),
                if (i['status'] != 'Possible' && i['status'] != 'Resolved') SdPill('${i['severity']}', tone: SdTone.neutral, dot: false, large: true),
              ]),
              const SizedBox(height: 10),
              Text('${i['title']}', style: context.tt.titleMedium),
              const SizedBox(height: 6),
              Text(
                [if ('${i['server_name']}'.isNotEmpty) '${i['server_name']}', '${i['age']} ago'].join(' · '),
                style: context.tt.bodySmall!.copyWith(color: c.mute),
              ),
              const SizedBox(height: 2),
              Text(
                lead.isNotEmpty ? 'Lead: $lead' : (((i['nobody_on_it'] as bool?) ?? i['status'] == 'Active') ? 'Nobody on it yet' : ''),
                style: context.tt.bodySmall!.copyWith(color: lead.isEmpty ? c.bad : c.mute, fontWeight: FontWeight.w600),
              ),
            ]),
          ),
        ]),
        if (a.isNotEmpty) ...[
          const SizedBox(height: 12),
          Wrap(spacing: 8, runSpacing: 8, children: [
            if (a.contains('confirm'))
              FilledButton(
                onPressed: _busy ? null : () => _simple('confirm', title: 'Confirm $_num?', message: 'It becomes an open incident and everyone with Incident access can join it.', confirm: 'Confirm incident'),
                child: const Text('Confirm incident'),
              ),
            if (a.contains('dismiss'))
              OutlinedButton(
                onPressed: _busy ? null : () => _simple('dismiss', title: 'Dismiss $_num?', message: 'It closes as not a real incident and does not come back.', confirm: 'Dismiss'),
                child: const Text('Dismiss'),
              ),
            if (a.contains('join'))
              FilledButton(
                key: const Key('incident-detail-join'),
                onPressed: _busy ? null : () => _simple('join', title: "You're on $_num?", message: 'You become the lead if nobody leads it. Everyone else with Incident access is told.', confirm: "I'm on it"),
                child: const Text("I'm on it"),
              ),
            if (a.contains('leave'))
              OutlinedButton(
                onPressed: _busy ? null : () => _simple('leave', title: 'Leave $_num?', message: 'If you lead it, the next helper takes the lead.', confirm: 'Leave'),
                child: const Text('Leave'),
              ),
            if (a.contains('invite')) OutlinedButton(onPressed: _busy ? null : _invite, child: const Text('Ask for help')),
            if (a.contains('status')) OutlinedButton(onPressed: _busy ? null : _status, child: const Text('Status')),
            if (a.contains('reopen'))
              OutlinedButton(
                onPressed: _busy ? null : () => _simple('reopen', title: 'Reopen $_num?', message: 'It becomes an open incident again.', confirm: 'Reopen'),
                child: const Text('Reopen'),
              ),
            if (a.contains('note')) OutlinedButton(onPressed: _busy ? null : _note, child: const Text('Add note')),
            if (a.contains('false_positive')) TextButton(onPressed: _busy ? null : _falsePositive, child: const Text('False positive')),
          ]),
        ],
        const SdSectionTitle('What Sahdev found'),
        SdPanel(children: [
          for (final ch in checks)
            SdRow(
              child: Row(children: [
                Expanded(child: Text('${ch['check']}', style: context.tt.bodyMedium)),
                Text('${ch['value']}', style: SdText.mono(context, size: 13, color: c.fg)),
                const SizedBox(width: 8),
                SdPill(ch['level'] == 'incident' ? 'Incident' : 'Warning', tone: ch['level'] == 'incident' ? SdTone.bad : SdTone.warn),
              ]),
            ),
          if (checks.isEmpty && i['source'] == 'server_check')
            const SdRow(child: Text('Every check on this server is fine now.')),
          if ('${i['summary']}'.isNotEmpty) SdRow(child: Text('${i['summary']}')),
          if ('${i['steps']}'.isNotEmpty) SdRow(child: Text('Suggested steps:\n${i['steps']}')),
          if (checks.isEmpty && i['source'] != 'server_check' && '${i['summary']}'.isEmpty) const SdRow(child: Text('No details recorded.')),
        ]),
        const SdSectionTitle('People'),
        SdPanel(children: [
          if (people.isEmpty) SdRow(child: Text(i['status'] == 'Active' ? 'Nobody is handling it yet. Everyone with Incident access was alerted.' : 'Nobody joined.')),
          for (final p in people) SdKV('${p['name']}', '${p['role_label']}'),
        ]),
        SdSectionTitle('Tickets (${linked.length})', trailing: a.contains('link') ? TextButton(onPressed: _busy ? null : () => _ticket('link', null), child: const Text('Link a ticket')) : null),
        SdPanel(children: [
          if (linked.isEmpty) const SdRow(child: Text('No tickets linked.')),
          for (final t in linked) _ticketRow(t, a.contains('unlink') ? [('Remove', 'unlink')] : const []),
        ]),
        if (maybe.isNotEmpty) ...[
          const SdSectionTitle('Maybe related'),
          SdPanel(children: [
            for (final t in maybe) _ticketRow(t, a.contains('link') ? [('Link', 'link'), ('Not related', 'unlink')] : const []),
          ]),
        ],
        const SdSectionTitle('Timeline'),
        SdPanel(children: [
          if (timeline.isEmpty) const SdRow(child: Text('Nothing yet.')),
          for (final e in timeline)
            SdRow(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('${e['actor']} · ${e['age']} ago', style: context.tt.bodySmall!.copyWith(color: c.mute)),
                if ('${e['body']}'.isNotEmpty) ...[const SizedBox(height: 2), Text('${e['body']}')],
              ]),
            ),
        ]),
      ],
    );
  }

  Widget _ticketRow(Map<String, dynamic> t, List<(String, String)> buttons) {
    final c = context.sd;
    final id = sdId(t['ticket_id']);
    return SdRow(
      onTap: id > 0 ? () => sdOpenRecord(context, SdRecord.ticket, id) : null,
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('${t['subject']}', style: context.tt.titleSmall!.copyWith(color: id > 0 ? c.rust : null), maxLines: 2, overflow: TextOverflow.ellipsis),
        const SizedBox(height: 2),
        Text(
          ['${t['tid']}'.isEmpty ? '' : '#${t['tid']}', '${t['client']}', '${t['ticket_status']}'].where((s) => s.isNotEmpty).join(' · '),
          style: context.tt.bodySmall!.copyWith(color: c.mute),
        ),
        const SizedBox(height: 4),
        Text('${t['confidence_label']}${'${t['reason']}'.isEmpty ? '' : ': ${t['reason']}'}', style: context.tt.bodySmall!.copyWith(color: c.soft)),
        if (buttons.isNotEmpty)
          Wrap(spacing: 8, children: [
            for (final (label, op) in buttons) TextButton(onPressed: _busy ? null : () => _ticket(op, t), child: Text(label)),
          ]),
      ]),
    );
  }
}
