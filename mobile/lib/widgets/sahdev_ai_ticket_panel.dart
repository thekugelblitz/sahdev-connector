import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../providers/auth_provider.dart';
import '../providers/ticket_provider.dart';
import '../ui/sd_ui.dart';

/// Sahdev AI for one ticket: reads the thread, explains the problem and drafts a reply.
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
  String _intent = 'auto';
  String _tone = 'Professional';
  int _depth = 3;
  bool _showOptions = false;
  bool _feedSummary = true;
  bool _includeNotes = true;
  bool _includeTools = true;
  bool _isRewriting = false;
  final _instruction = TextEditingController();
  final _techContext = TextEditingController();

  static const _intents = [
    ('auto', 'AI decides'),
    ('solution', 'Guide to a fix'),
    ('more_info', 'Need more info'),
    ('checking', 'Still checking'),
    ('resolved', 'Resolved'),
    ('escalate', 'Escalate'),
    ('duplicate', 'Duplicate'),
    ('out_of_scope', 'Out of scope'),
    ('abuse', 'Abuse report'),
    ('handle_it', 'Handle it'),
  ];
  static const _tones = ['Professional', 'Friendly', 'Empathetic', 'Technical', 'Strict'];

  @override
  void dispose() {
    _instruction.dispose();
    _techContext.dispose();
    super.dispose();
  }

  Future<void> _draft() async {
    final auth = context.read<AuthProvider>();
    final tp = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    HapticFeedback.lightImpact();
    final ok = await tp.analyzeTicketAi(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      ticketId: widget.ticketId,
      tone: _tone,
      intent: _intent,
      intensity: _depth,
      customInstruction: _instruction.text.trim(),
      technicalContext: _techContext.text.trim(),
      feedSummary: _feedSummary,
      includeNotes: _includeNotes,
      includeTools: _includeTools,
    );
    if (!ok && mounted) {
      showSdSnack(context, 'The AI could not draft a reply. Check the connection and try again.', error: true);
    }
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
              if (ai != null && !busy)
                TextButton(
                  onPressed: _draft,
                  style: TextButton.styleFrom(foregroundColor: c.creamMute, minimumSize: const Size(48, 36)),
                  child: const Text('Redraft'),
                ),
            ]),
          ),
          if (busy) _busy(context),
          if (!busy && ai == null) _setup(context),
          if (!busy && ai != null) _result(context, ai, reply),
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
        Text('Reading the thread and checking the account…', style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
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

  Widget _setup(BuildContext context) {
    final c = context.sd;
    final field = InputDecoration(
      filled: true,
      fillColor: c.ink2,
      hintStyle: context.tt.bodyMedium!.copyWith(color: c.creamMute),
      labelStyle: context.tt.bodyMedium!.copyWith(color: c.creamMute),
      enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(10), borderSide: BorderSide(color: c.ink3)),
      focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(10), borderSide: BorderSide(color: c.brand, width: 1.6)),
    );
    Widget toggle(String label, bool v, ValueChanged<bool> on) => SwitchListTile(
          value: v,
          onChanged: on,
          dense: true,
          contentPadding: EdgeInsets.zero,
          title: Text(label, style: context.tt.bodyMedium!.copyWith(color: c.cream)),
        );

    return Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('Reads the whole thread and drafts a reply. Nothing reaches the client until you send it.',
            style: context.tt.bodyMedium!.copyWith(color: c.creamMute)),
        const SizedBox(height: 14),
        Text('Kind of reply', style: context.tt.labelMedium!.copyWith(color: c.creamMute)),
        const SizedBox(height: 8),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final i in _intents) _chip(context, i.$2, _intent == i.$1, () => setState(() => _intent = i.$1)),
        ]),
        const SizedBox(height: 14),
        Text('Tone', style: context.tt.labelMedium!.copyWith(color: c.creamMute)),
        const SizedBox(height: 8),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final t in _tones) _chip(context, t, _tone == t, () => setState(() => _tone = t)),
        ]),
        const SizedBox(height: 4),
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
            child: Slider(
              value: _depth.toDouble(),
              min: 1,
              max: 5,
              divisions: 4,
              label: '$_depth',
              onChanged: (v) => setState(() => _depth = v.round()),
            ),
          ),
          TextField(
            controller: _instruction,
            style: context.tt.bodyMedium!.copyWith(color: c.cream),
            decoration: field.copyWith(labelText: 'Extra instruction', hintText: 'Ask for their server login'),
          ),
          const SizedBox(height: 10),
          TextField(
            controller: _techContext,
            minLines: 2,
            maxLines: 5,
            style: SdText.mono(context, size: 12, color: c.cream),
            decoration: field.copyWith(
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
          toggle('Use the ticket summary', _feedSummary, (v) => setState(() => _feedSummary = v)),
          toggle('Read private staff notes', _includeNotes, (v) => setState(() => _includeNotes = v)),
          toggle('Use server check results', _includeTools, (v) => setState(() => _includeTools = v)),
        ],
        const SizedBox(height: 12),
        FilledButton(
          onPressed: _draft,
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          child: const Text('Draft a reply'),
        ),
      ]),
    );
  }

  Widget _result(BuildContext context, Map<String, dynamic> ai, String reply) {
    final c = context.sd;
    final cause = ai['root_cause']?.toString() ?? '';
    final plan = ai['internal_action_plan']?.toString() ?? '';
    Widget note(String label, String text) => Padding(
          padding: const EdgeInsets.only(bottom: 10),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: context.tt.labelMedium!.copyWith(color: c.creamMute)),
            const SizedBox(height: 4),
            Text(text, style: context.tt.bodyMedium!.copyWith(color: c.cream)),
          ]),
        );
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (cause.isNotEmpty || plan.isNotEmpty)
        Container(
          color: c.ink2,
          padding: const EdgeInsets.fromLTRB(14, 12, 14, 2),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (cause.isNotEmpty) note('What is going on', cause),
            if (plan.isNotEmpty) note('For staff (not sent)', plan),
          ]),
        ),
      if (reply.isNotEmpty)
        Padding(
          padding: const EdgeInsets.fromLTRB(14, 14, 14, 14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text('Reply to the client', style: context.tt.labelMedium!.copyWith(color: c.creamMute)),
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
          ]),
        ),
    ]);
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
