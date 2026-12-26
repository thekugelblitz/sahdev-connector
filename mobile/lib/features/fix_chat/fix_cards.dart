import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';
import 'fix_chat_api.dart';

/// Fix card states after which nothing is left to press.
const _settled = {'applied', 'done', 'undone', 'failed', 'expired', 'cancelled'};

String _stateLabel(String s) =>
    s == 'offered' ? 'Asked the customer' : (s.isEmpty ? '' : '${s[0].toUpperCase()}${s.substring(1).replaceAll('_', ' ')}');

/// The colour of a fix or change state.
SdTone changeTone(String state) => switch (state.toLowerCase()) {
      'applied' || 'done' || 'kept' => SdTone.ok,
      'failed' || 'stuck' => SdTone.bad,
      'pending' || 'running' || 'offered' || 'open' => SdTone.warn,
      _ => SdTone.neutral,
    };

/// A server time: Unix seconds (the change history in WHMCS) or a date text. Null when it is neither.
DateTime? fixDate(Object? raw) {
  final s = '${raw ?? ''}';
  if (RegExp(r'^\d{9,11}$').hasMatch(s)) return DateTime.fromMillisecondsSinceEpoch(int.parse(s) * 1000);
  return DateTime.tryParse(s.contains('T') ? s : s.replaceFirst(' ', 'T'))?.toLocal();
}

/// "10 Dec, 14:02" from a server time; the text itself when it is not a time.
String fixTime(Object? raw) {
  final t = fixDate(raw);
  return t == null ? '${raw ?? ''}' : DateFormat('d MMM, HH:mm').format(t);
}

/// Asks, then undoes change [opId]. Returns the updated entry, or null when kept or refused.
Future<Map<String, dynamic>?> undoChange(BuildContext context, {required String opId, required String label}) async {
  final ok = await confirmChange(context,
      title: 'Undo this change?',
      message: 'Sahdev puts back what was there before: $label. The undo is logged with your name.',
      confirmLabel: 'Undo');
  if (!ok || !context.mounted) return null;
  final res = await FixChatApi.undo(context, opId);
  if (!context.mounted) return null;
  final data = res.data ?? const <String, dynamic>{};
  final done = res.success && data['ok'] != false;
  showSdSnack(context, '${data['message'] ?? res.message ?? (done ? 'Undone.' : 'Sahdev could not undo it.')}', error: !done);
  if (!done) return null;
  return Map<String, dynamic>.from((data['entry'] as Map?) ?? const {});
}

/// A fix Sahdev proposes: what is there now, what it becomes, and Apply or Ask the customer.
class FixCard extends StatefulWidget {
  final Map<String, dynamic> card;
  final String chatUuid;

  /// Gets the chat message the connector answers with (for Apply, it holds the change card).
  final ValueChanged<Map<String, dynamic>> onMessage;

  const FixCard({super.key, required this.card, required this.chatUuid, required this.onMessage});

  @override
  State<FixCard> createState() => _FixCardState();
}

class _FixCardState extends State<FixCard> {
  late String _state = '${widget.card['state'] ?? ''}';
  bool _busy = false;

  bool get _oneWay => widget.card['one_way'] == true;
  int get _hours => int.tryParse('${widget.card['undo_hours'] ?? ''}') ?? 0;

  /// 2.2.35: a step the AI proposed through MCP connectors (connector 6.9.82+): staff apply it, never the customer.
  bool get _mcp => widget.card['fix'] == 'mcp';

  /// What the card says it changes: the old Now / Change to when sent, else the reason and the lines (inputs).
  String get _what {
    final c = widget.card;
    final now = '${c['now'] ?? ''}', to = '${c['change_to'] ?? ''}';
    if (now.isNotEmpty || to.isNotEmpty) return 'Now: $now\nChange to: $to';
    final lines = ((c['lines'] as List?) ?? const []).map((l) => '$l').where((l) => l.isNotEmpty).join('\n');
    return [('${c['why'] ?? ''}'), lines].where((t) => t.isNotEmpty).join('\n\n');
  }

  @override
  void didUpdateWidget(FixCard old) {
    super.didUpdateWidget(old);
    if (old.card != widget.card) _state = '${widget.card['state'] ?? ''}';
  }

  Future<void> _run(Future<OpsResult> Function() call, String state) async {
    setState(() => _busy = true);
    final res = await call();
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (res.success) _state = state;
    });
    if (!res.success) {
      showSdSnack(context, res.message ?? 'Sahdev could not do that.', error: true);
      return;
    }
    final message = res.data?['message'];
    if (message is Map) widget.onMessage(Map<String, dynamic>.from(message));
  }

  Future<void> _apply() async {
    final c = widget.card;
    final undo = _oneWay
        ? 'This cannot be undone.'
        : (_hours > 0 ? 'You can undo it for $_hours ${_hours == 1 ? 'hour' : 'hours'}.' : 'You can undo it under Changes.');
    final ok = await confirmChange(context,
        title: 'Apply this fix?',
        message: '${c['title']} on ${c['domain']}.\n\n$_what\n\n$undo It is logged with your name.',
        confirmLabel: 'Apply',
        destructive: _oneWay);
    if (!ok || !mounted) return;
    await _run(() => FixChatApi.apply(context, widget.chatUuid, '${c['key']}'), 'applied');
  }

  Future<void> _offer() async {
    var where = '';
    final ok = await confirmChange(context,
        title: 'Ask the customer?',
        message: 'Sahdev asks the customer to approve "${widget.card['title']}" on their ticket or live chat.',
        confirmLabel: 'Ask',
        extra: (ctx, _) => TextField(
              key: const Key('fix-offer-where'),
              autofocus: true,
              onChanged: (v) => where = v,
              decoration: const InputDecoration(labelText: 'Ticket number or live chat link'),
            ));
    if (!ok || !mounted) return;
    if (where.trim().isEmpty) {
      showSdSnack(context, 'Type a ticket number or a live chat link.', error: true);
      return;
    }
    await _run(() => FixChatApi.offer(context, widget.chatUuid, '${widget.card['key']}', where.trim()), 'offered');
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final card = widget.card;
    final where = [card['domain'], card['account']].map((v) => '${v ?? ''}').where((v) => v.isNotEmpty).join(' · ');
    return SdPanel(divided: false, padding: const EdgeInsets.fromLTRB(14, 12, 14, 14), children: [
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Padding(padding: const EdgeInsets.only(top: 2), child: Icon(Icons.build_outlined, size: 18, color: c.rust)),
        const SizedBox(width: 8),
        Expanded(child: Text('${card['title'] ?? 'Fix'}', style: context.tt.titleSmall)),
        if (_state.isNotEmpty && _state != 'proposed') ...[const SizedBox(width: 8), SdPill(_stateLabel(_state), tone: changeTone(_state))],
      ]),
      if (where.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text(where, style: SdText.mono(context))),
      const SizedBox(height: 8),
      if ('${card['now'] ?? ''}'.isNotEmpty || '${card['change_to'] ?? ''}'.isNotEmpty) ...[
        SdKV('Now', '${card['now'] ?? ''}', mono: true),
        SdKV('Change to', '${card['change_to'] ?? ''}', mono: true),
      ] else ...[
        if (_mcp) const Padding(padding: EdgeInsets.only(bottom: 6), child: SdPill('Through MCP', tone: SdTone.brand)),
        if ('${card['why'] ?? ''}'.isNotEmpty) Text('${card['why']}', style: context.tt.bodySmall),
        for (final line in ((card['lines'] as List?) ?? const []))
          Padding(padding: const EdgeInsets.only(top: 4), child: Text('$line', style: SdText.mono(context))),
      ],
      const SizedBox(height: 8),
      Align(
        alignment: Alignment.centerLeft,
        child: _oneWay
            ? const SdPill('Cannot be undone', tone: SdTone.bad)
            : Text(_hours > 0 ? 'Can be undone for $_hours ${_hours == 1 ? 'hour' : 'hours'}' : 'Can be undone',
                style: context.tt.bodySmall!.copyWith(color: c.mute)),
      ),
      if (!_settled.contains(_state)) ...[
        const SizedBox(height: 12),
        Wrap(spacing: 8, runSpacing: 8, children: [
          FilledButton(
            style: _oneWay ? FilledButton.styleFrom(backgroundColor: c.bad, foregroundColor: c.onBad) : null,
            onPressed: _busy ? null : _apply,
            child: const Text('Apply'),
          ),
          // Only fixes the customer may approve with their PIN (never an MCP step).
          if (card['customer_may'] == true && !_mcp) OutlinedButton(onPressed: _busy ? null : _offer, child: const Text('Ask the customer')),
        ]),
      ],
    ]);
  }
}

/// A change Sahdev made: what, the result, who and when, and Undo while it can. Shows a change card in
/// the chat and an entry of the Changes list (which calls the change `id` and adds domain, status, via).
class ChangeCard extends StatefulWidget {
  final Map<String, dynamic> card;

  const ChangeCard({super.key, required this.card});

  @override
  State<ChangeCard> createState() => _ChangeCardState();
}

class _ChangeCardState extends State<ChangeCard> {
  late Map<String, dynamic> _card = widget.card;
  bool _busy = false;

  @override
  void didUpdateWidget(ChangeCard old) {
    super.didUpdateWidget(old);
    if (old.card != widget.card) _card = widget.card;
  }

  Future<void> _undo() async {
    setState(() => _busy = true);
    final entry = await undoChange(context, opId: '${_card['op_id'] ?? _card['id']}', label: '${_card['label']}');
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (entry != null) _card = {..._card, ...entry, 'can_undo': false, 'status': entry['status'] ?? 'undone'};
    });
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final e = _card;
    String s(String k) => '${e[k] ?? ''}';
    final where = [s('domain'), s('account')].where((v) => v.isNotEmpty).join(' · ');
    final via = s('via_text').isEmpty ? s('via') : s('via_text');
    final who = [s('by'), if (via.isNotEmpty) 'via $via', fixTime(e['at'])].where((v) => v.isNotEmpty).join(' · ');
    final canUndo = e['can_undo'] == true;
    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Padding(padding: const EdgeInsets.only(top: 2), child: Icon(Icons.history, size: 18, color: c.mute)),
          const SizedBox(width: 8),
          Expanded(child: Text(s('label').isEmpty ? 'Change' : s('label'), style: context.tt.titleSmall)),
          if (s('status').isNotEmpty) ...[const SizedBox(width: 8), SdPill(_stateLabel(s('status')), tone: changeTone(s('status')))],
        ]),
        if (where.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text(where, style: SdText.mono(context))),
        if (s('result').isNotEmpty) Padding(padding: const EdgeInsets.only(top: 6), child: Text(s('result'), style: context.tt.bodyMedium)),
        if (who.isNotEmpty)
          Padding(padding: const EdgeInsets.only(top: 4), child: Text(who, style: context.tt.bodySmall!.copyWith(color: c.mute))),
        if (e['one_way'] == true) const Padding(padding: EdgeInsets.only(top: 8), child: SdPill('Cannot be undone', tone: SdTone.bad)),
        if (canUndo)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Row(children: [
              Expanded(
                child: Text(s('undo_until').isEmpty ? 'Can be undone' : 'Can be undone until ${fixTime(e['undo_until'])}',
                    style: context.tt.bodySmall!.copyWith(color: c.mute)),
              ),
              OutlinedButton.icon(onPressed: _busy ? null : _undo, icon: const Icon(Icons.undo, size: 18), label: const Text('Undo')),
            ]),
          ),
      ]),
    );
  }
}
