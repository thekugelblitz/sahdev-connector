import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../features/shared/ops_client.dart';
import '../providers/auth_provider.dart';
import '../providers/ticket_provider.dart';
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
  bool _refining = false;
  bool _isRewriting = false;
  final _instruction = TextEditingController();
  final _techContext = TextEditingController();
  final _refine = TextEditingController();

  static const _quickChanges = ['Shorter', 'More detail', 'Friendlier', 'More formal', 'Ask for the details we need', 'Add next steps'];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadOptions());
  }

  @override
  void dispose() {
    _instruction.dispose();
    _techContext.dispose();
    _refine.dispose();
    super.dispose();
  }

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
    });
  }

  Future<void> _draft({bool force = false, String refine = ''}) async {
    final auth = context.read<AuthProvider>();
    final tp = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    HapticFeedback.lightImpact();
    setState(() {
      _editingSettings = false;
      _refining = false;
    });
    await tp.analyzeTicketAi(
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
      refine: refine,
    );
    if (refine.isNotEmpty && tp.aiError == null) _refine.clear();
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
    final showSetup = !busy && (ai == null || reply.isEmpty || _editingSettings);

    return Container(
      decoration: BoxDecoration(color: c.ink, borderRadius: BorderRadius.circular(18), border: Border.all(color: c.ink3)),
      clipBehavior: Clip.antiAlias,
      child: DefaultTextStyle.merge(
        style: TextStyle(color: c.cream),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Container(
            padding: const EdgeInsets.fromLTRB(14, 12, 8, 12),
            decoration: BoxDecoration(border: Border(bottom: BorderSide(color: c.ink3))),
            child: Row(children: [
              SdMark(size: 18, color: c.cream),
              const SizedBox(width: 8),
              Expanded(child: Text('Sahdev AI draft', style: context.tt.titleSmall!.copyWith(color: c.cream))),
              if (ai != null && reply.isNotEmpty && !busy)
                TextButton.icon(
                  onPressed: () => setState(() => _editingSettings = !_editingSettings),
                  style: TextButton.styleFrom(foregroundColor: c.creamMute, minimumSize: const Size(48, 36)),
                  icon: Icon(_editingSettings ? Icons.close_rounded : Icons.tune_rounded, size: 18),
                  label: Text(_editingSettings ? 'Close' : 'Settings'),
                ),
            ]),
          ),
          if (busy) _busy(context),
          if (!busy && tp.aiError != null) _error(context, tp.aiError!),
          if (showSetup) _setup(context, redraft: ai != null && reply.isNotEmpty),
          if (!busy && !showSetup && ai != null) _result(context, ai, reply),
          _polishRow(context),
        ]),
      ),
    );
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
          _TypeOut(text: reply, style: context.tt.bodyLarge!.copyWith(color: c.cream, height: 1.55)),
          const SizedBox(height: 14),
          FilledButton(
            onPressed: () {
              HapticFeedback.lightImpact();
              widget.onInsertReply(reply);
              showSdSnack(context, 'Draft is in the reply box. Check it, then send.');
            },
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            child: const Text('Use this reply'),
          ),
          const SizedBox(height: 8),
          Row(children: [
            Expanded(
              child: OutlinedButton.icon(
                onPressed: () => setState(() => _refining = !_refining),
                style: _onInk(context),
                icon: Icon(_refining ? Icons.expand_less_rounded : Icons.edit_note_rounded, size: 18),
                label: const Text('Change draft'),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: OutlinedButton.icon(
                onPressed: () => _draft(force: true),
                style: _onInk(context),
                icon: const Icon(Icons.refresh_rounded, size: 18),
                label: const Text('Regenerate'),
              ),
            ),
          ]),
          if (_refining) _refineBox(context),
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

  /// Further instructions after a draft, as typing into the WHMCS panel and regenerating.
  Widget _refineBox(BuildContext context) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.only(top: 12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        TextField(
          controller: _refine,
          autofocus: true,
          minLines: 2,
          maxLines: 5,
          style: context.tt.bodyMedium!.copyWith(color: c.cream),
          decoration: _field(context).copyWith(labelText: 'What should change?', hintText: 'Mention the refund takes 5 to 7 days'),
        ),
        const SizedBox(height: 8),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final q in _quickChanges)
            _chip(context, q, false, () {
              final t = _refine.text.trim();
              _refine.text = t.isEmpty ? q : '$t. $q';
              _refine.selection = TextSelection.collapsed(offset: _refine.text.length);
            }),
        ]),
        const SizedBox(height: 10),
        _label(context, 'Tone'),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final t in _tones) _chip(context, t, _tone == t, () => setState(() => _tone = t)),
        ]),
        const SizedBox(height: 12),
        FilledButton(
          onPressed: () {
            final text = _refine.text.trim();
            if (text.isEmpty) {
              showSdSnack(context, 'Say what should change, or pick one of the suggestions.');
              return;
            }
            _draft(force: true, refine: text);
          },
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          child: const Text('Redraft with these changes'),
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
            label: widget.text,
            child: ExcludeSemantics(
              child: Text.rich(TextSpan(children: [
                TextSpan(text: _words.take(n).join(' ')),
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
