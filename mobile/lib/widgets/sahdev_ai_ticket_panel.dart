import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../features/shared/ops_client.dart';
import '../providers/auth_provider.dart';
import '../providers/ticket_provider.dart';
import '../services/draft_store.dart';
import '../utils/draft_parts.dart';
import '../ui/sd_ui.dart';

/// Sahdev AI for one ticket, as the WHMCS ticket panel: the same reply kinds (set in Sahdev),
/// tones, dive intensity, context switches, AI model and test method; then the analysis, the
/// draft and its notes and score, with "Change the draft" (further instructions) and Regenerate.
/// The draft only goes into the reply box; staff review and send it themselves.
class SahdevAiTicketPanel extends StatefulWidget {
  final int ticketId;
  final TextEditingController replyController;
  final Function(String) onInsertReply;

  const SahdevAiTicketPanel({super.key, required this.ticketId, required this.replyController, required this.onInsertReply});

  @override
  State<SahdevAiTicketPanel> createState() => _SahdevAiTicketPanelState();
}

class _SahdevAiTicketPanelState extends State<SahdevAiTicketPanel> {
  // The panel's own lists come from the connector (mobile_ticket_ai_options); these are its fallbacks.
  List<(String, String)> _intents = const [('AUTO', 'Auto (AI decides)')];
  List<String> _tones = const ['Professional', 'Technical', 'Friendly', 'Strict', 'Custom'];
  List<(int, String)> _providers = const [];
  List<(String, String)> _methods = const [];

  String _intent = 'AUTO';
  String _tone = 'Professional';
  int _depth = 3;
  bool _useSummary = true;
  bool _includeTools = true;
  bool _includeNotes = false;
  bool _includeHistory = false;
  int _providerId = 0; // 0: the admin's saved choice
  String _method = '';

  bool _showOptions = false;
  bool _editingSettings = false; // back to the settings after a draft
  bool _isRewriting = false;
  final _instruction = TextEditingController();
  final _techContext = TextEditingController();
  final _refine = TextEditingController();

  // Closed until staff open it, so the ticket comes first. Opening loads the options and the extras.
  bool _open = false;
  bool _loaded = false;
  String _tab = 'draft';
  Map<String, dynamic>? _extras; // mobile_ticket_ai_tool state; null on an older connector
  String _working = ''; // the extras op running
  Map<String, dynamic>? _memory; // "What Sahdev remembers" (op memory), loaded when its tab opens
  String? _memoryError;
  bool _scoring = false;
  Map<String, dynamic>? _replyScore;
  final _saveTitle = TextEditingController();
  final _saveText = TextEditingController();

  // Refining in rounds (as the WHMCS ticket panel): the draft as paragraphs staff edit, their requests
  // so far, and the replies left out. Kept on the phone per ticket (DraftStore.ticketAiRefine).
  List<String> _parts = [];
  String _partsFrom = ''; // the reply _parts came from; a new reply starts over
  List<String> _turns = [];
  Set<int> _excluded = {};
  /// "Read the whole ticket" for Redraft: off reads the client's newest message and Sahdev's findings (faster).
  bool _fullTicket = false;
  List<Map<String, dynamic>>? _messages; // the ticket's replies; null on a connector older than 6.9.44

  static const _quickChanges = ['Shorter', 'Warmer greeting', 'Remove old context', 'Drop the step-by-step guide',
      'More formal', 'Simpler words', 'Ask for the details we still need', 'Add next steps'];

  // What staff ask Sahdev for is kept per ticket like the reply itself (DraftStore).
  late final List<DraftBinding> _drafts = [
    DraftStore.bind(_instruction, 'ticket_ai_instruction_${widget.ticketId}'),
    DraftStore.bind(_techContext, 'ticket_ai_context_${widget.ticketId}'),
    DraftStore.bind(_refine, 'ticket_ai_refine_box_${widget.ticketId}'),
  ];

  @override
  void initState() {
    super.initState();
    _drafts; // bound now, so a kept request is back before the panel opens
  }

  @override
  void dispose() {
    for (final d in _drafts) {
      d.dispose();
    }
    _instruction.dispose();
    _techContext.dispose();
    _refine.dispose();
    _saveTitle.dispose();
    _saveText.dispose();
    super.dispose();
  }

  void _toggle() {
    HapticFeedback.selectionClick();
    setState(() => _open = !_open);
    if (_open && !_loaded) {
      _loaded = true;
      _loadOptions();
      _loadRefine();
      _tool('state');
    }
  }

  void _openTab(String tab) {
    setState(() => _tab = tab);
    if (tab == 'save' && _saveText.text.trim().isEmpty) _saveText.text = widget.replyController.text.trim();
    if (tab == 'memory' && _memory == null && _working.isEmpty) _loadMemory();
  }

  /// "What Sahdev remembers": Context Engine 2 customer memory for this ticket, as the AI gets it.
  Future<void> _loadMemory() async {
    setState(() => _working = 'memory');
    final res = await OpsClient.call(context, 'mobile_ticket_ai_tool', params: {'ticket_id': '${widget.ticketId}', 'op': 'memory'});
    if (!mounted) return;
    setState(() {
      _working = '';
      final m = res.data?['memory'];
      _memory = res.success && m is Map ? Map<String, dynamic>.from(m) : null;
      _memoryError = _memory == null ? (res.message ?? 'Sahdev could not load its memory. Try again.') : null;
    });
  }

  /// One of the WHMCS panel's extras (summary, history, saved replies, server checks).
  Future<Map<String, dynamic>?> _tool(String op, {Map<String, String> extra = const {}, String? done}) async {
    setState(() => _working = op);
    final res = await OpsClient.call(context, 'mobile_ticket_ai_tool',
        post: op != 'state', params: {'ticket_id': '${widget.ticketId}', 'op': op, ...extra});
    if (!mounted) return null;
    setState(() {
      _working = '';
      if (res.success && res.data?['can'] is Map) _extras = res.data;
    });
    if (!res.success) {
      if (op != 'state') showSdSnack(context, res.message ?? 'Sahdev could not do that. Try again.', error: true);
      return null;
    }
    if (done != null) showSdSnack(context, done);
    return res.data;
  }

  /// The WHMCS panel's reply score, for what is in the reply box now.
  Future<void> _score() async {
    final text = widget.replyController.text.trim();
    if (text.isEmpty) {
      showSdSnack(context, 'Write or insert a reply in the box below first.');
      return;
    }
    setState(() {
      _scoring = true;
      _replyScore = null;
    });
    final res = await OpsClient.call(context, 'mobile_ticket_ai_analyze',
        post: true, params: {'ticket_id': '${widget.ticketId}', 'score_draft': '1', 'reply_text': text, 'is_ai_generated': '0'});
    if (!mounted) return;
    setState(() {
      _scoring = false;
      if (res.success) _replyScore = Map<String, dynamic>.from((res.data?['score'] as Map?) ?? const {});
    });
    if (!res.success) showSdSnack(context, res.message ?? 'The reply was not scored. Try again.', error: true);
  }

  Future<void> _loadRefine() async {
    final m = await DraftStore.map(DraftStore.ticketAiRefine(widget.ticketId));
    if (!mounted || m == null) return;
    setState(() {
      _partsFrom = '${m['from'] ?? ''}';
      _parts = [for (final p in (m['parts'] as List? ?? const [])) '$p'];
      _turns = [for (final t in (m['turns'] as List? ?? const [])) '$t'];
      _excluded = {for (final i in (m['excluded'] as List? ?? const [])) if (i is num) i.toInt()};
      _fullTicket = m['full'] == true;
    });
  }

  void _saveRefine() => DraftStore.setMap(DraftStore.ticketAiRefine(widget.ticketId),
      {'from': _partsFrom, 'parts': _parts, 'turns': _turns, 'excluded': _excluded.toList(), 'full': _fullTicket});

  Future<void> _loadOptions() async {
    final res = await OpsClient.call(context, 'mobile_ticket_ai_options', params: {'ticket_id': '${widget.ticketId}'});
    if (!mounted || !res.success || res.data == null) return; // an older connector: keep the fallbacks
    final d = res.data!;
    final defaults = Map<String, dynamic>.from((d['defaults'] as Map?) ?? {});
    setState(() {
      final intents = [for (final i in (d['intents'] as List? ?? const [])) ('${(i as Map)['key']}', '${i['label']}')];
      if (intents.isNotEmpty) _intents = intents;
      final tones = [for (final t in (d['tones'] as List? ?? const [])) '$t'];
      if (tones.isNotEmpty) _tones = tones;
      _providers = [for (final p in (d['providers'] as List? ?? const [])) ((((p as Map)['id']) as num).toInt(), '${p['name']}')];
      _methods = [for (final m in (d['methods'] as List? ?? const [])) ('${(m as Map)['key']}', '${m['label']}')];
      _intent = '${defaults['intent'] ?? _intents.first.$1}';
      if (_tones.contains(defaults['tone'])) _tone = '${defaults['tone']}';
      _depth = (defaults['intensity'] as num?)?.toInt() ?? 3;
      _useSummary = defaults['use_summary'] != false;
      _includeTools = defaults['include_tools'] != false;
      _includeNotes = defaults['include_admin_notes'] == true;
      _includeHistory = defaults['include_history'] == true;
      if (d['messages'] is List) _messages = [for (final m in d['messages'] as List) Map<String, dynamic>.from(m as Map)];
    });
  }

  /// A draft. With [refine]: one more round on the current draft, with the edited paragraphs and every
  /// request so far (an older connector gets only this request, as before). Without: a fresh thread.
  Future<void> _draft({bool force = false, String refine = ''}) async {
    final auth = context.read<AuthProvider>();
    final tp = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    HapticFeedback.lightImpact();
    final rounds = _messages != null;
    setState(() {
      _editingSettings = false;
      if (refine.isEmpty) _turns = [];
    });
    final ok = await tp.analyzeTicketAi(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      ticketId: widget.ticketId,
      tone: _tone,
      intent: _intent,
      intensity: _depth,
      customInstruction: _instruction.text.trim(),
      technicalContext: _techContext.text.trim(),
      feedSummary: _useSummary,
      includeNotes: _includeNotes,
      includeTools: _includeTools,
      includeHistory: _includeHistory,
      providerId: _providerId,
      diagnosticMethod: _includeTools ? _method : '',
      forceRegenerate: force,
      refine: rounds ? '' : refine,
      refineDraft: rounds && refine.isNotEmpty ? joinDraft(_parts) : '',
      refineTurns: rounds && refine.isNotEmpty ? [..._turns, refine] : const [],
      excludeMessages: _excluded.toList(),
      refineFull: rounds && _fullTicket,
    );
    if (!mounted) return;
    if (refine.isNotEmpty && ok) {
      setState(() => _turns = [..._turns, refine]);
      _refine.clear();
    }
    _saveRefine();
  }

  void _removePart(int i) {
    HapticFeedback.selectionClick();
    final text = _parts[i];
    setState(() => _parts = [..._parts]..removeAt(i));
    _saveRefine();
    showSdSnack(context, 'Paragraph removed.', actionLabel: 'Undo', onAction: () {
      if (!mounted) return;
      setState(() => _parts = [..._parts]..insert(i.clamp(0, _parts.length), text));
      _saveRefine();
    });
  }

  Future<void> _editPart(int i) async {
    final ctrl = TextEditingController(text: _parts[i]);
    final text = await showSdDialog<String>(
      context,
      builder: (ctx) => AlertDialog(
        title: const Text('Edit paragraph'),
        content: TextField(controller: ctrl, autofocus: true, minLines: 3, maxLines: 10),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
          FilledButton(onPressed: () => Navigator.pop(ctx, ctrl.text), child: const Text('Save')),
        ],
      ),
    );
    ctrl.dispose();
    if (text == null || !mounted) return;
    setState(() => _parts = [..._parts]..replaceRange(i, i + 1, splitDraft(text))); // emptied: removed
    _saveRefine();
  }

  /// "Messages Sahdev reads": untick replies to leave them out of every draft for this ticket.
  Future<void> _pickMessages() async {
    final list = _messages ?? const [];
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setSheet) => SafeArea(
          child: ConstrainedBox(
            constraints: BoxConstraints(maxHeight: MediaQuery.of(ctx).size.height * 0.75),
            child: ListView(shrinkWrap: true, padding: const EdgeInsets.fromLTRB(16, 0, 16, 16), children: [
              Text('Messages Sahdev reads', style: ctx.tt.titleMedium),
              const SizedBox(height: 4),
              Text(
                list.isEmpty
                    ? 'This ticket has no replies yet. Sahdev always reads the first message.'
                    : 'Sahdev always reads the first message, then the newest ticked replies up to your limit. Untick old or misleading ones.',
                style: ctx.tt.bodySmall,
              ),
              for (final m in list)
                CheckboxListTile(
                  contentPadding: EdgeInsets.zero,
                  controlAffinity: ListTileControlAffinity.leading,
                  value: !_excluded.contains((m['id'] as num).toInt()),
                  onChanged: (v) {
                    final id = (m['id'] as num).toInt();
                    setSheet(() {});
                    setState(() => v == true ? _excluded.remove(id) : _excluded.add(id));
                    _saveRefine();
                  },
                  title: Text('${m['admin'] == true ? 'Staff' : 'Client'}: ${m['author']} · ${m['date']}${m['sent_by_default'] == true ? '' : ' · older'}',
                      style: ctx.tt.labelMedium),
                  subtitle: Text('${m['snippet']}', maxLines: 2, overflow: TextOverflow.ellipsis),
                ),
            ]),
          ),
        ),
      ),
    );
  }

  Future<void> _polish() async {
    final text = widget.replyController.text.trim();
    if (text.isEmpty) {
      showSdSnack(context, 'Write a rough reply in the box below first, then polish it.');
      return;
    }
    final auth = context.read<AuthProvider>();
    final tp = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() => _isRewriting = true);
    final rewritten = await tp.rewriteDraftReply(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      ticketId: widget.ticketId,
      draft: text,
      tone: _tone,
      intensity: _depth,
      customInstruction: _instruction.text.trim(),
      technicalContext: _techContext.text.trim(),
    );
    if (!mounted) return;
    setState(() => _isRewriting = false);
    if (rewritten != null && rewritten.isNotEmpty) {
      final before = widget.replyController.text;
      widget.replyController.text = rewritten;
      showSdSnack(context, 'Your reply was polished.', actionLabel: 'Undo', onAction: () => widget.replyController.text = before);
    } else {
      showSdSnack(context, 'Could not polish the reply. Try again.', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final tp = context.watch<TicketProvider>();
    final ai = tp.aiAnalysis;
    final busy = tp.isAiAnalyzing;
    final reply = ai?['client_reply']?.toString() ?? '';
    if (reply.isNotEmpty && reply != _partsFrom) {
      _partsFrom = reply; // a new draft: its paragraphs, unedited
      _parts = splitDraft(reply);
    }
    final showSetup = !busy && (ai == null || reply.isEmpty || _editingSettings);
    final status = busy ? 'Drafting a reply…' : (reply.isNotEmpty ? 'A draft reply is ready' : 'Draft a reply, summarise, check the server');

    return Container(
      decoration: BoxDecoration(color: c.ink, borderRadius: BorderRadius.circular(18), border: Border.all(color: c.ink3)),
      clipBehavior: Clip.antiAlias,
      child: DefaultTextStyle.merge(
        style: TextStyle(color: c.cream),
        child: SdReveal(child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Semantics(
            button: true,
            expanded: _open,
            child: InkWell(
              onTap: _toggle,
              child: Container(
                padding: const EdgeInsets.fromLTRB(14, 12, 10, 12),
                decoration: BoxDecoration(border: _open ? Border(bottom: BorderSide(color: c.ink3)) : null),
                child: Row(children: [
                  SdMark(size: 18, color: c.cream),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text('Sahdev AI', style: context.tt.titleSmall!.copyWith(color: c.cream)),
                      if (!_open) Text(status, style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
                    ]),
                  ),
                  if (busy && !_open) ...[SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: c.brand)), const SizedBox(width: 10)],
                  if (_open && _tab == 'draft' && ai != null && reply.isNotEmpty && !busy)
                    TextButton.icon(
                      onPressed: () => setState(() => _editingSettings = !_editingSettings),
                      style: TextButton.styleFrom(foregroundColor: c.creamMute, minimumSize: const Size(48, 36)),
                      icon: Icon(_editingSettings ? Icons.close_rounded : Icons.tune_rounded, size: 18),
                      label: Text(_editingSettings ? 'Close' : 'Settings'),
                    ),
                  AnimatedRotation(
                    turns: _open ? 0.5 : 0,
                    duration: const Duration(milliseconds: 180),
                    child: Icon(Icons.expand_more_rounded, color: c.creamMute),
                  ),
                ]),
              ),
            ),
          ),
          if (_open) ...[
            _tabs(context),
            if (_tab == 'draft') ...[
              if (busy) _busy(context),
              if (!busy && tp.aiError != null) _error(context, tp.aiError!),
              if (showSetup) _setup(context, redraft: ai != null && reply.isNotEmpty),
              if (!busy && !showSetup && ai != null) _result(context, ai, reply),
              _polishRow(context),
              _scoreRow(context),
            ],
            if (_tab == 'summary')
              _textTab(context,
                  text: '${_extras?['summary'] ?? ''}',
                  empty: 'A short summary of the whole ticket. Drafts use it when "Use the ticket summary" is on.',
                  make: 'summary_make',
                  makeLabel: 'Summarise this ticket',
                  remake: 'Update',
                  remove: 'summary_delete'),
            if (_tab == 'history')
              _extras?['is_client'] == false
                  ? _note(context, 'This ticket is from a guest, not a WHMCS client, so there are no past tickets to read.')
                  : _textTab(context,
                      text: '${_extras?['history'] ?? ''}',
                      empty: 'What the client\'s earlier tickets were about. Drafts use it when "Include past tickets" is on.',
                      make: 'history_make',
                      makeLabel: 'Read past tickets',
                      remake: 'Update',
                      remove: 'history_delete'),
            if (_tab == 'checks') _checksTab(context),
            if (_tab == 'save') _saveTab(context),
            if (_tab == 'memory') _memoryTab(context),
          ],
        ])),
      ),
    );
  }

  /// Draft first; the rest only when this admin's Sahdev role allows it (and the connector has it).
  Widget _tabs(BuildContext context) {
    final can = Map<String, dynamic>.from((_extras?['can'] as Map?) ?? const {});
    final tabs = [
      ('draft', 'Draft'),
      if (can['summary'] == true) ('summary', 'Summary'),
      if (can['history'] == true) ('history', 'Past tickets'),
      if (can['checks'] == true) ('checks', 'Checks'),
      if (can['knowledge'] == true) ('save', 'Save'),
      if (can['memory'] == true) ('memory', 'Memory'),
    ];
    if (tabs.length == 1) return const SizedBox.shrink();
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 0),
      child: Row(children: [
        for (final t in tabs) Padding(padding: const EdgeInsets.only(right: 6), child: _chip(context, t.$2, _tab == t.$1, () => _openTab(t.$1))),
      ]),
    );
  }

  Widget _note(BuildContext context, String text) => Padding(
        padding: const EdgeInsets.fromLTRB(14, 14, 14, 16),
        child: Text(text, style: context.tt.bodyMedium!.copyWith(color: context.sd.creamMute)),
      );

  Widget _working2(BuildContext context, String text) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 16, 14, 16),
      child: Row(children: [
        SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: c.brand)),
        const SizedBox(width: 12),
        Expanded(child: Text(text, style: context.tt.bodyMedium!.copyWith(color: c.creamMute))),
      ]),
    );
  }

  /// Summary or past tickets: the saved text, or a button to make it; again or remove.
  Widget _textTab(BuildContext context,
      {required String text, required String empty, required String make, required String makeLabel, required String remake, required String remove}) {
    final c = context.sd;
    if (_working == make) return _working2(context, 'Reading the ticket. This can take a little while…');
    if (_working == 'state' && _extras == null) return _working2(context, 'Loading…');
    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (text.isEmpty)
          Text(empty, style: context.tt.bodyMedium!.copyWith(color: c.creamMute))
        else
          Container(
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: c.ink2, borderRadius: BorderRadius.circular(10)),
            child: SelectableText(text, style: context.tt.bodyMedium!.copyWith(color: c.cream, height: 1.5)),
          ),
        const SizedBox(height: 12),
        if (text.isEmpty)
          FilledButton(onPressed: _working.isEmpty ? () => _tool(make) : null, style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)), child: Text(makeLabel))
        else
          Row(children: [
            Expanded(
              child: OutlinedButton.icon(
                onPressed: _working.isEmpty ? () => _tool(make) : null,
                style: _onInk(context),
                icon: const Icon(Icons.refresh_rounded, size: 18),
                label: Text(remake),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: OutlinedButton.icon(
                onPressed: _working.isEmpty ? () => _tool(remove, done: 'Removed. Drafts will not use it.') : null,
                style: _onInk(context),
                icon: const Icon(Icons.delete_outline_rounded, size: 18),
                label: const Text('Remove'),
              ),
            ),
          ]),
      ]),
    );
  }

  /// The customer's other recent tickets and chats the AI reads, with this ticket's own summary first.
  Widget _memoryTab(BuildContext context) {
    final c = context.sd;
    final m = _memory;
    if (_working == 'memory') return _working2(context, 'Loading…');
    if (m == null) {
      return Padding(
        padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(_memoryError ?? 'Loading…', style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
          const SizedBox(height: 12),
          OutlinedButton.icon(onPressed: _loadMemory, style: _onInk(context), icon: const Icon(Icons.refresh_rounded, size: 18), label: const Text('Try again')),
        ]),
      );
    }
    if (m['engine'] != 'v2') {
      return _note(context, 'Customer memory is part of Context Engine 2. Turn it on in Sahdev Cloud: Settings > Privacy & AI context > Context Engine.');
    }
    final whose = m['scope'] == 'contact' ? 'this person\'s' : 'this client account\'s';
    final items = [for (final it in (m['items'] as List? ?? const [])) if (it is Map) Map<String, dynamic>.from(it)];
    final self = m['this'] is Map ? Map<String, dynamic>.from(m['this'] as Map) : null;
    // Context Engine 4 (connector 6.10.16), only for roles with the "Client Memory" permission.
    final client = m['client'] is Map && (m['client'] as Map).isNotEmpty ? Map<String, dynamic>.from(m['client'] as Map) : null;
    Widget heading(String text) => Padding(
          padding: const EdgeInsets.only(top: 14, bottom: 6),
          child: Text(text, style: context.tt.titleSmall!.copyWith(color: c.cream, fontWeight: FontWeight.w700)),
        );
    Widget card(Map<String, dynamic> it) {
      final tags = [if (it['linked'] == true) 'Became this ticket', it['ai'] == true ? 'AI summary' : 'Digest, no AI'];
      return Container(
        margin: const EdgeInsets.only(bottom: 8),
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(color: c.ink2, borderRadius: BorderRadius.circular(10)),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('${it['label'] ?? ''}', style: context.tt.bodyMedium!.copyWith(color: c.cream, fontWeight: FontWeight.w600)),
          const SizedBox(height: 2),
          Text(tags.join(' · '), style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
          const SizedBox(height: 6),
          SelectableText('${it['text'] ?? ''}', style: context.tt.bodyMedium!.copyWith(color: c.cream, height: 1.5)),
        ]),
      );
    }

    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('What the AI reads about $whose conversations of the last ${m['days']} days. Memory is deleted after ${m['keep_days']} days.',
            style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
        if (client != null) ...[
          heading('The client'),
          Text(['${client['type'] ?? ''}', 'Mood: ${client['mood'] ?? ''}'].where((t) => t.isNotEmpty).join(' · '), style: context.tt.bodyMedium!.copyWith(color: c.cream)),
          for (final g in (client['groups'] as List? ?? const []).whereType<Map>()) ...[
            const SizedBox(height: 8),
            Text('${g['title'] ?? ''}', style: context.tt.bodySmall!.copyWith(color: c.creamMute, fontWeight: FontWeight.w600)),
            for (final it in (g['items'] as List? ?? const []).whereType<Map>())
              Text('• ${it['text'] ?? ''}${it['staff_only'] == true ? ' (staff only)' : ''}', style: context.tt.bodyMedium!.copyWith(color: c.cream, height: 1.5)),
          ],
        ],
        if (self != null) ...[heading('This ticket'), card(self)],
        heading('Other tickets and chats'),
        if (items.isEmpty) Text('Nothing else in this time.', style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
        for (final it in items) card(it),
        const SizedBox(height: 4),
        OutlinedButton.icon(onPressed: _loadMemory, style: _onInk(context), icon: const Icon(Icons.refresh_rounded, size: 18), label: const Text('Refresh')),
      ]),
    );
  }

  /// The WHMCS panel's server checks: the newest run, one line per check, and Run again.
  Widget _checksTab(BuildContext context) {
    final c = context.sd;
    if (_working == 'checks_run') return _working2(context, 'Running the server checks. This can take a minute…');
    final checks = _extras?['checks'] as Map?;
    final runs = [for (final r in (checks?['runs'] as List? ?? const [])) Map<String, dynamic>.from(r as Map)];
    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (checks == null)
          Text('No server checks for this ticket yet. Checks look at the client\'s domain, DNS, mail and server.',
              style: context.tt.bodyMedium!.copyWith(color: c.creamMute))
        else ...[
          Text('Last run ${checks['at']}', style: SdText.mono(context, size: 12, color: c.creamMute)),
          const SizedBox(height: 8),
          if (runs.isEmpty) Text('That run found nothing to check.', style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
          for (final r in runs)
            Container(
              margin: const EdgeInsets.only(bottom: 8),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(color: c.ink2, borderRadius: BorderRadius.circular(10)),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Icon(r['ok'] == true ? Icons.check_circle_outline_rounded : Icons.error_outline_rounded,
                      size: 18, color: r['ok'] == true ? const Color(0xFF8FD6A3) : const Color(0xFFFF9A8E)),
                  const SizedBox(width: 8),
                  Expanded(child: Text('${r['check']}', style: SdText.mono(context, size: 12, color: c.cream))),
                ]),
                if ('${r['text']}'.isNotEmpty) ...[
                  const SizedBox(height: 6),
                  SelectableText('${r['text']}', style: context.tt.bodySmall!.copyWith(color: c.creamMute, height: 1.45)),
                ],
              ]),
            ),
        ],
        if (_methods.isNotEmpty) ...[
          const SizedBox(height: 4),
          _dropdown<String>(context, label: 'Test method', value: _method, items: [('', 'As set in Sahdev'), ..._methods], onChanged: (v) => setState(() => _method = v)),
        ],
        const SizedBox(height: 12),
        FilledButton(
          onPressed: _working.isEmpty ? () => _tool('checks_run', extra: {'method': _method}) : null,
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          child: Text(checks == null ? 'Run server checks' : 'Run the checks again'),
        ),
      ]),
    );
  }

  /// Keep a good reply for next time: as a Sahdev saved reply, or a KB draft, optionally made general by the AI.
  Widget _saveTab(BuildContext context) {
    final c = context.sd;
    if (_working == 'template') return _working2(context, 'Making it general: names, dates and account details come out…');
    Future<void> save(String op) async {
      final title = _saveTitle.text.trim();
      final text = _saveText.text.trim();
      if (title.isEmpty || text.isEmpty) {
        showSdSnack(context, 'Give it a title and some text first.');
        return;
      }
      final res = await _tool(op, extra: {'title': title, 'text': text});
      if (!mounted || res == null) return;
      showSdSnack(this.context, op == 'save_kb' ? 'Saved as a KB draft in Sahdev\'s saved replies.' : 'Saved. Find it under Insert in the reply box.');
      _saveTitle.clear();
    }

    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('Keep a reply for next time. It starts with what is in the reply box.', style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
        const SizedBox(height: 12),
        TextField(
          controller: _saveTitle,
          style: context.tt.bodyMedium!.copyWith(color: c.cream),
          decoration: _field(context).copyWith(labelText: 'Title', hintText: 'DNS change takes up to 24 hours'),
        ),
        const SizedBox(height: 10),
        TextField(
          controller: _saveText,
          minLines: 4,
          maxLines: 10,
          style: context.tt.bodyMedium!.copyWith(color: c.cream),
          decoration: _field(context).copyWith(labelText: 'Text', alignLabelWithHint: true),
        ),
        Align(
          alignment: Alignment.centerLeft,
          child: TextButton.icon(
            onPressed: _working.isEmpty
                ? () async {
                    if (_saveText.text.trim().isEmpty) _saveText.text = widget.replyController.text.trim();
                    if (_saveText.text.trim().isEmpty) {
                      showSdSnack(context, 'Write or insert a reply first.');
                      return;
                    }
                    final res = await _tool('template', extra: {'text': _saveText.text.trim()});
                    final t = '${res?['template'] ?? ''}';
                    if (mounted && t.isNotEmpty) setState(() => _saveText.text = t);
                  }
                : null,
            style: TextButton.styleFrom(foregroundColor: c.cream, padding: EdgeInsets.zero),
            icon: const Icon(Icons.auto_fix_high_outlined, size: 18),
            label: const Text('Make it general with AI'),
          ),
        ),
        const SizedBox(height: 4),
        FilledButton(
          onPressed: _working.isEmpty ? () => save('save_reply') : null,
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          child: const Text('Save as a saved reply'),
        ),
        const SizedBox(height: 8),
        OutlinedButton(
          onPressed: _working.isEmpty ? () => save('save_kb') : null,
          style: _onInk(context).copyWith(minimumSize: const WidgetStatePropertyAll(Size.fromHeight(48))),
          child: const Text('Save as a KB article draft'),
        ),
        const SizedBox(height: 6),
        Text('Sahdev never writes to the WHMCS knowledge base. Add the draft there yourself when it is ready.',
            style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
      ]),
    );
  }

  /// The WHMCS panel's reply score, for the staff member's own reply.
  Widget _scoreRow(BuildContext context) {
    final c = context.sd;
    final s = _replyScore;
    int? n(String k) => (s?[k] is num) ? (s![k] as num).toInt() : int.tryParse('${s?[k] ?? ''}');
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      InkWell(
        onTap: _scoring ? null : _score,
        child: Container(
          padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
          decoration: BoxDecoration(border: Border(top: BorderSide(color: c.ink3))),
          child: Row(children: [
            Icon(Icons.fact_check_outlined, size: 18, color: c.creamMute),
            const SizedBox(width: 10),
            Expanded(child: Text('Score the reply in the box before you send it.', style: context.tt.bodyMedium!.copyWith(color: c.creamMute))),
            if (_scoring)
              SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: c.brand))
            else
              Icon(Icons.chevron_right_rounded, color: c.creamMute),
          ]),
        ),
      ),
      if (s != null && s.isNotEmpty)
        Padding(
          padding: const EdgeInsets.fromLTRB(14, 0, 14, 14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(
              [
                if (n('SCORE') != null) 'Score ${n('SCORE')}',
                if (n('CLARITY') != null) 'Clarity ${n('CLARITY')}%',
                if (n('TONE_SCORE') != null) 'Tone ${n('TONE_SCORE')}%',
                if (n('COMPLETENESS') != null) 'Complete ${n('COMPLETENESS')}%',
              ].join(' · '),
              style: SdText.mono(context, size: 12, color: (n('SCORE') ?? 0) >= 80 ? const Color(0xFF8FD6A3) : const Color(0xFFF2C46D)),
            ),
            if ('${s['REPLY_NOTES'] ?? ''}'.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text('${s['REPLY_NOTES']}', style: context.tt.bodySmall!.copyWith(color: c.creamMute, height: 1.45)),
            ],
          ]),
        ),
    ]);
  }

  Widget _busy(BuildContext context) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.all(16),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        ClipRRect(
          borderRadius: BorderRadius.circular(2),
          child: LinearProgressIndicator(minHeight: 2, backgroundColor: c.ink3, color: c.brand),
        ),
        const SizedBox(height: 12),
        Text(
          _includeTools ? 'Reading the thread and checking the account and server…' : 'Reading the thread and the account…',
          style: context.tt.bodyMedium!.copyWith(color: c.creamMute),
        ),
      ]),
    );
  }

  Widget _error(BuildContext context, String message) {
    final c = context.sd;
    return Container(
      margin: const EdgeInsets.fromLTRB(14, 12, 14, 0),
      padding: const EdgeInsets.fromLTRB(12, 10, 6, 10),
      decoration: BoxDecoration(color: const Color(0x33FF7A6B), borderRadius: BorderRadius.circular(10), border: Border.all(color: const Color(0x66FF7A6B))),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        const Padding(padding: EdgeInsets.only(top: 2), child: Icon(Icons.error_outline_rounded, size: 18, color: Color(0xFFFF9A8E))),
        const SizedBox(width: 10),
        Expanded(child: Text(message, style: context.tt.bodyMedium!.copyWith(color: c.cream))),
        TextButton(
          onPressed: () => _draft(force: true),
          style: TextButton.styleFrom(foregroundColor: c.cream, minimumSize: const Size(48, 32)),
          child: const Text('Try again'),
        ),
      ]),
    );
  }

  Widget _chip(BuildContext context, String label, bool on, VoidCallback onTap) {
    final c = context.sd;
    return Semantics(
      selected: on,
      button: true,
      child: Material(
        color: on ? c.cream : Colors.transparent,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(9), side: BorderSide(color: on ? c.cream : const Color(0xFF3D3832))),
        child: InkWell(
          borderRadius: BorderRadius.circular(9),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 11),
            child: SizedBox(
              height: 34,
              child: Center(widthFactor: 1, child: Text(label, style: context.tt.labelMedium!.copyWith(color: on ? c.ink : c.cream))),
            ),
          ),
        ),
      ),
    );
  }

  InputDecoration _field(BuildContext context) {
    final c = context.sd;
    return InputDecoration(
      filled: true,
      fillColor: c.ink2,
      hintStyle: context.tt.bodyMedium!.copyWith(color: c.creamMute),
      labelStyle: context.tt.bodyMedium!.copyWith(color: c.creamMute),
      enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(10), borderSide: BorderSide(color: c.ink3)),
      focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(10), borderSide: BorderSide(color: c.brand, width: 1.6)),
    );
  }

  Widget _label(BuildContext context, String text) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: Text(text, style: context.tt.labelMedium!.copyWith(color: context.sd.creamMute)),
      );

  Widget _dropdown<T>(BuildContext context, {required String label, required T value, required List<(T, String)> items, required ValueChanged<T> onChanged}) {
    final c = context.sd;
    return DropdownButtonFormField<T>(
      initialValue: items.any((i) => i.$1 == value) ? value : items.first.$1,
      dropdownColor: c.ink2,
      iconEnabledColor: c.creamMute,
      style: context.tt.bodyMedium!.copyWith(color: c.cream),
      decoration: _field(context).copyWith(labelText: label),
      items: [for (final i in items) DropdownMenuItem(value: i.$1, child: Text(i.$2))],
      onChanged: (v) {
        if (v != null) onChanged(v);
      },
    );
  }

  Widget _setup(BuildContext context, {required bool redraft}) {
    final c = context.sd;
    Widget toggle(String label, String? hint, bool v, ValueChanged<bool> on) => SwitchListTile(
          value: v,
          onChanged: on,
          dense: true,
          contentPadding: EdgeInsets.zero,
          title: Text(label, style: context.tt.bodyMedium!.copyWith(color: c.cream)),
          subtitle: hint == null ? null : Text(hint, style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
        );

    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (!redraft) ...[
          Text('Reads the whole thread and drafts a reply. Nothing reaches the client until you send it.',
              style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
          const SizedBox(height: 14),
        ],
        _label(context, 'Kind of reply'),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final i in _intents) _chip(context, i.$2, _intent == i.$1, () => setState(() => _intent = i.$1)),
        ]),
        const SizedBox(height: 14),
        _label(context, 'Tone'),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final t in _tones) _chip(context, t, _tone == t, () => setState(() => _tone = t)),
        ]),
        const SizedBox(height: 10),
        TextField(
          controller: _instruction,
          minLines: 1,
          maxLines: 4,
          style: context.tt.bodyMedium!.copyWith(color: c.cream),
          decoration: _field(context).copyWith(
            labelText: _tone == 'Custom' ? 'How it should sound, and what to say' : 'Instructions for the AI (optional)',
            hintText: 'Ask for their server login, keep it short',
          ),
        ),
        Align(
          alignment: Alignment.centerLeft,
          child: TextButton.icon(
            onPressed: () => setState(() => _showOptions = !_showOptions),
            style: TextButton.styleFrom(foregroundColor: c.creamMute, padding: EdgeInsets.zero),
            icon: Icon(_showOptions ? Icons.expand_less_rounded : Icons.expand_more_rounded, size: 18),
            label: const Text('More options'),
          ),
        ),
        if (_showOptions) ...[
          Row(children: [
            Text('How deep to look', style: context.tt.bodyMedium!.copyWith(color: c.cream)),
            const Spacer(),
            Text('$_depth of 5', style: SdText.mono(context, color: c.creamMute)),
          ]),
          SliderTheme(
            data: SliderTheme.of(context).copyWith(
              activeTrackColor: c.brand,
              inactiveTrackColor: c.ink3,
              thumbColor: c.brand,
              overlayColor: c.brand.withAlpha(40),
              trackHeight: 3,
            ),
            child: Slider(value: _depth.toDouble(), min: 1, max: 5, divisions: 4, label: '$_depth', onChanged: (v) => setState(() => _depth = v.round())),
          ),
          TextField(
            controller: _techContext,
            minLines: 2,
            maxLines: 5,
            style: SdText.mono(context, size: 12, color: c.cream),
            decoration: _field(context).copyWith(
              labelText: 'Technical details',
              hintText: 'Paste an error, log lines or DNS output',
              suffixIcon: IconButton(
                tooltip: 'Paste',
                color: c.creamMute,
                icon: const Icon(Icons.content_paste_rounded, size: 18),
                onPressed: () async {
                  final data = await Clipboard.getData('text/plain');
                  if (data?.text != null) setState(() => _techContext.text = data!.text!);
                },
              ),
            ),
          ),
          const SizedBox(height: 6),
          toggle('Use the ticket summary', null, _useSummary, (v) => setState(() => _useSummary = v)),
          toggle('Include past tickets', 'The client\'s earlier tickets, summarised', _includeHistory, (v) => setState(() => _includeHistory = v)),
          toggle('Use server check results', null, _includeTools, (v) => setState(() => _includeTools = v)),
          toggle('Read private staff notes', null, _includeNotes, (v) => setState(() => _includeNotes = v)),
          if (_includeTools && _methods.isNotEmpty) ...[
            const SizedBox(height: 6),
            _dropdown<String>(context, label: 'Test method', value: _method, items: [('', 'As set in Sahdev'), ..._methods], onChanged: (v) => setState(() => _method = v)),
          ],
          if (_providers.isNotEmpty) ...[
            const SizedBox(height: 10),
            _dropdown<int>(context, label: 'AI model', value: _providerId, items: [(0, 'Your default'), ..._providers], onChanged: (v) => setState(() => _providerId = v)),
          ],
        ],
        const SizedBox(height: 12),
        FilledButton(
          onPressed: () => _draft(force: redraft),
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          child: Text(redraft ? 'Draft again with these settings' : 'Draft a reply'),
        ),
      ]),
    );
  }

  Widget _result(BuildContext context, Map<String, dynamic> ai, String reply) {
    final c = context.sd;
    final cause = ai['root_cause']?.toString() ?? '';
    final plan = ai['internal_action_plan']?.toString() ?? '';
    final notes = ai['reply_notes']?.toString() ?? '';
    final risk = ai['risk_level']?.toString() ?? '';
    final score = (ai['score'] as num?)?.toInt();
    final cached = ai['cached'] == true;
    final testLine = ai['diagnostic_line']?.toString() ?? '';
    Widget note(String label, String text) => Padding(
          padding: const EdgeInsets.only(bottom: 10),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: context.tt.labelMedium!.copyWith(color: c.creamMute)),
            const SizedBox(height: 4),
            SelectableText(text, style: context.tt.bodyMedium!.copyWith(color: c.cream)),
          ]),
        );
    Widget pill(String text, Color color) => Container(
          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
          decoration: BoxDecoration(borderRadius: BorderRadius.circular(999), border: Border.all(color: color.withAlpha(140))),
          child: Text(text, style: context.tt.labelSmall!.copyWith(color: color)),
        );
    final riskColor = switch (risk.toLowerCase()) {
      'high' || 'critical' => const Color(0xFFFF9A8E),
      'medium' => const Color(0xFFF2C46D),
      _ => const Color(0xFF8FD6A3),
    };

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (cause.isNotEmpty || plan.isNotEmpty || notes.isNotEmpty || testLine.isNotEmpty)
        Container(
          color: c.ink2,
          padding: const EdgeInsets.fromLTRB(14, 12, 14, 2),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (cause.isNotEmpty) note('What is going on', cause),
            if (plan.isNotEmpty) note('For staff (not sent)', plan),
            if (notes.isNotEmpty) note('Before you send', notes),
            if (testLine.isNotEmpty) note('Server checks', testLine),
          ]),
        ),
      Padding(
        padding: const EdgeInsets.fromLTRB(14, 14, 14, 14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(children: [
            Expanded(child: Text('Reply to the client', style: context.tt.labelMedium!.copyWith(color: c.creamMute))),
            if (risk.isNotEmpty) ...[pill('Risk: $risk', riskColor), const SizedBox(width: 6)],
            if (score != null) pill('Score $score', score >= 80 ? const Color(0xFF8FD6A3) : const Color(0xFFF2C46D)),
          ]),
          if (cached)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text('Saved from an earlier run with the same settings. Regenerate for a fresh one.',
                  style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
            ),
          const SizedBox(height: 6),
          for (var i = 0; i < _parts.length; i++)
            Container(
              padding: const EdgeInsets.only(top: 6, bottom: 6),
              decoration: BoxDecoration(border: Border(bottom: BorderSide(color: c.ink3))),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Expanded(child: _TypeOut(text: _parts[i], style: context.tt.bodyLarge!.copyWith(color: c.cream, height: 1.55))),
                IconButton(
                  onPressed: () => _editPart(i),
                  tooltip: 'Edit this paragraph',
                  visualDensity: VisualDensity.compact,
                  icon: Icon(Icons.edit_outlined, size: 18, color: c.creamMute),
                ),
                IconButton(
                  onPressed: () => _removePart(i),
                  tooltip: 'Remove this paragraph',
                  visualDensity: VisualDensity.compact,
                  icon: Icon(Icons.close_rounded, size: 18, color: c.creamMute),
                ),
              ]),
            ),
          if (_parts.isEmpty)
            Text('Every paragraph is removed. Undo, or ask Sahdev for a new draft.', style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
          const SizedBox(height: 14),
          FilledButton(
            onPressed: () {
              final reply = joinDraft(_parts);
              if (reply.isEmpty) return;
              HapticFeedback.lightImpact();
              widget.onInsertReply(reply);
              showSdSnack(context, 'Draft is in the reply box. Check it, then send.');
            },
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            child: const Text('Use this reply'),
          ),
          _refineBox(context),
          const SizedBox(height: 8),
          OutlinedButton.icon(
            onPressed: () => _draft(force: true),
            style: _onInk(context),
            icon: const Icon(Icons.refresh_rounded, size: 18),
            label: const Text('Regenerate'),
          ),
        ]),
      ),
    ]);
  }

  /// Outlined buttons on the dark panel: the theme's light button background would hide the label.
  ButtonStyle _onInk(BuildContext context) {
    final c = context.sd;
    return OutlinedButton.styleFrom(
      foregroundColor: c.cream,
      backgroundColor: Colors.transparent,
      side: BorderSide(color: c.ink3),
      padding: const EdgeInsets.symmetric(horizontal: 10),
    );
  }

  /// Work on the draft in rounds, as the WHMCS ticket panel: the requests so far, suggestions, what to change,
  /// Redraft, and which messages Sahdev reads. Always under the draft, as on the web.
  Widget _refineBox(BuildContext context) {
    final c = context.sd;
    return Container(
      margin: const EdgeInsets.only(top: 14),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(border: Border.all(color: c.ink3), borderRadius: BorderRadius.circular(12)),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        for (var i = 0; i < _turns.length; i++)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Text('You: ${_turns[i]}  ·  Draft ${i + 2}', style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
          ),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final q in _quickChanges)
            _chip(context, q, false, () {
              final t = _refine.text.trim();
              _refine.text = t.isEmpty ? q : '$t. $q';
              _refine.selection = TextSelection.collapsed(offset: _refine.text.length);
            }),
        ]),
        const SizedBox(height: 10),
        TextField(
          controller: _refine,
          minLines: 2,
          maxLines: 5,
          style: context.tt.bodyMedium!.copyWith(color: c.cream),
          decoration: _field(context).copyWith(hintText: 'What should change? e.g. Drop the old refund details, keep the steps.'),
        ),
        const SizedBox(height: 8),
        FilledButton.icon(
          onPressed: () {
            final text = _refine.text.trim();
            if (text.isEmpty) {
              showSdSnack(context, 'Say what should change, or pick one of the suggestions.');
              return;
            }
            _draft(force: true, refine: text);
          },
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          icon: const Icon(Icons.send_rounded, size: 18),
          label: const Text('Redraft'),
        ),
        SwitchListTile(
          contentPadding: EdgeInsets.zero,
          dense: true,
          value: _fullTicket,
          onChanged: (v) {
            setState(() => _fullTicket = v);
            _saveRefine();
          },
          // The panel is dark in both themes: the default (dark) list text was invisible on it.
          title: Text('Read the whole ticket', style: context.tt.bodyMedium!.copyWith(color: c.cream)),
          subtitle: Text('Off is faster: Sahdev reads the newest client message, and the whole ticket when you ask about what they said.',
              style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
        ),
        if (_messages != null)
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton.icon(
              onPressed: _pickMessages,
              icon: const Icon(Icons.forum_outlined, size: 18),
              label: Text(_excluded.isEmpty ? 'Messages Sahdev reads' : 'Messages Sahdev reads (${_excluded.length} left out)'),
            ),
          ),
      ]),
    );
  }

  Widget _polishRow(BuildContext context) {
    final c = context.sd;
    return InkWell(
      onTap: _isRewriting ? null : _polish,
      child: Container(
        padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
        decoration: BoxDecoration(border: Border(top: BorderSide(color: c.ink3))),
        child: Row(children: [
          Icon(Icons.auto_fix_high_outlined, size: 18, color: c.creamMute),
          const SizedBox(width: 10),
          Expanded(
            child: Text('Wrote a rough reply? Polish it into a full one.', style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
          ),
          if (_isRewriting)
            SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: c.brand))
          else
            Icon(Icons.chevron_right_rounded, color: c.creamMute),
        ]),
      ),
    );
  }
}

/// Reveals a fresh draft word by word (about 1.5 s); tap to show it all. Off under reduced motion.
class _TypeOut extends StatefulWidget {
  final String text;
  final TextStyle style;
  const _TypeOut({required this.text, required this.style});

  @override
  State<_TypeOut> createState() => _TypeOutState();
}

class _TypeOutState extends State<_TypeOut> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this);
  late List<String> _words;

  @override
  void initState() {
    super.initState();
    _start();
  }

  @override
  void didUpdateWidget(_TypeOut old) {
    super.didUpdateWidget(old);
    if (old.text != widget.text) _start();
  }

  void _start() {
    _words = widget.text.split(' ');
    _c.duration = Duration(milliseconds: (_words.length * 22).clamp(300, 1600));
    _c.forward(from: 0);
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (context.reduceMotion) _c.value = 1;
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return GestureDetector(
      onTap: () => _c.value = 1,
      child: AnimatedBuilder(
        animation: _c,
        builder: (_, __) {
          final n = (_words.length * Curves.easeOutCubic.transform(_c.value)).ceil();
          final done = _c.value >= 1;
          return Semantics(
            label: boldRuns(widget.text).map((r) => r.$1).join(),
            child: ExcludeSemantics(
              child: Text.rich(TextSpan(children: [
                for (final r in boldRuns(_words.take(n).join(' ')))
                  TextSpan(text: r.$1, style: r.$2 ? const TextStyle(fontWeight: FontWeight.w700) : null),
                if (!done)
                  WidgetSpan(
                    alignment: PlaceholderAlignment.middle,
                    child: Container(width: 2, height: 16, margin: const EdgeInsets.only(left: 2), color: context.sd.brand),
                  ),
              ]), style: widget.style),
            ),
          );
        },
      ),
    );
  }
}
