import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'tool_views.dart';
import 'tools_api.dart';

const _dnsTypes = ['A', 'AAAA', 'MX', 'TXT', 'NS', 'CNAME', 'CAA', 'SOA'];

/// One card on the screen: a tool, what it was given, and how it went.
class _Card {
  final CloudTool tool;
  final String value;
  Map<String, String> options;
  ToolRun? run;
  bool open = false;
  _Card(this.tool, this.value, this.options);
}

/// Sahdev Cloud's free tools on the phone: type a domain, web address, IP or MAC address and get a checkup.
class ToolsScreen extends StatefulWidget {
  const ToolsScreen({super.key});

  @override
  State<ToolsScreen> createState() => _ToolsScreenState();
}

class _ToolsScreenState extends State<ToolsScreen> {
  final _input = TextEditingController();
  final _focus = FocusNode();
  List<CloudTool>? _tools;
  String? _error;
  Subject? _subject;
  List<_Card> _cards = [];
  int _round = 0;

  @override
  void initState() {
    super.initState();
    _loadTools();
  }

  @override
  void dispose() {
    _input.dispose();
    _focus.dispose();
    super.dispose();
  }

  Future<void> _loadTools() async {
    setState(() => _error = null);
    try {
      final tools = await ToolsApi.list();
      if (mounted) setState(() => _tools = tools);
    } on ToolsError catch (e) {
      if (mounted) setState(() => _error = e.message);
    }
  }

  CloudTool? _tool(String key) => _tools?.where((t) => t.key == key).firstOrNull;

  Future<void> _runCard(_Card card, int round) async {
    setState(() => card.run = null);
    final run = await ToolsApi.run(card.tool, card.value, card.options);
    if (!mounted || round != _round) return;
    setState(() => card.run = run);
  }

  /// Runs the cards three at a time, so a checkup stays within Sahdev Cloud's public limits.
  Future<void> _runAll(List<_Card> cards) async {
    final round = _round;
    var next = 0;
    Future<void> worker() async {
      while (next < cards.length && round == _round && mounted) {
        await _runCard(cards[next++], round);
      }
    }

    await Future.wait([worker(), worker(), worker()]);
  }

  void _check() {
    final subject = detectSubject(_input.text);
    if (subject == null || _tools == null) return;
    _focus.unfocus();
    final cards = [
      for (final key in checkupKeys[subject.kind]!)
        if (_tool(key) case final t? when toolFits(t, subject)) _Card(t, valueFor(t, subject), {...t.options}),
    ];
    setState(() {
      _round++;
      _subject = subject;
      _cards = cards;
    });
    _runAll(cards);
  }

  /// Adds one more check for the same subject, or runs [tool] on its sample when nothing is typed yet.
  void _addOne(CloudTool tool) {
    var subject = _subject;
    if (subject == null || !toolFits(tool, subject)) {
      final typed = detectSubject(_input.text);
      if (typed != null && toolFits(tool, typed)) {
        subject = typed;
      } else {
        _input.text = tool.sample;
        subject = detectSubject(tool.sample);
      }
      if (subject == null) return;
      setState(() {
        _round++;
        _subject = subject;
        _cards = [];
      });
    }
    final existing = _cards.where((c) => c.tool.key == tool.key).firstOrNull;
    if (existing != null) {
      setState(() => existing.open = true);
      return;
    }
    final card = _Card(tool, valueFor(tool, subject), {...tool.options})..open = true;
    setState(() => _cards = [..._cards, card]);
    _runCard(card, _round);
  }

  void _clear() {
    setState(() {
      _round++;
      _input.clear();
      _subject = null;
      _cards = [];
    });
    _focus.requestFocus();
  }

  @override
  Widget build(BuildContext context) {
    final typed = detectSubject(_input.text);
    return Scaffold(
      appBar: AppBar(title: const Text('Tools')),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 8, 16, 32), keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag, children: [
        TextField(
          key: const Key('tools-input'),
          controller: _input,
          focusNode: _focus,
          autocorrect: false,
          enableSuggestions: false,
          keyboardType: TextInputType.url,
          textInputAction: TextInputAction.search,
          onChanged: (_) => setState(() {}),
          onSubmitted: (_) => _check(),
          decoration: InputDecoration(
            hintText: 'Domain, web address, IP or MAC',
            prefixIcon: const Icon(Icons.travel_explore_rounded),
            suffixIcon: _input.text.isEmpty ? null : IconButton(tooltip: 'Clear', icon: const Icon(Icons.close_rounded), onPressed: _clear),
          ),
        ),
        const SizedBox(height: 10),
        FilledButton.icon(
          key: const Key('tools-check'),
          onPressed: typed != null && _tools != null ? _check : null,
          icon: const Icon(Icons.play_arrow_rounded),
          label: Text(typed == null ? 'Check' : 'Check ${_kindWord(typed.kind)}'),
        ),
        if (_input.text.trim().isNotEmpty && typed == null)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text('That is not a domain, web address, IP or MAC address yet.', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
          ),
        if (_error != null)
          Padding(
            padding: const EdgeInsets.only(top: 24),
            child: SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'Tools did not load', message: _error, actionLabel: 'Try again', onAction: _loadTools),
          )
        else if (_tools == null)
          const SdLoadingList()
        else if (_subject == null)
          ..._catalogue()
        else
          ..._report(),
      ]),
    );
  }

  String _kindWord(SubjectKind k) => switch (k) { SubjectKind.domain => 'domain', SubjectKind.ip => 'address', SubjectKind.network => 'network', SubjectKind.mac => 'MAC address' };

  /// Before the first check: what the tools can do, by group. Tapping one tries it.
  List<Widget> _catalogue() {
    final groups = <String, List<CloudTool>>{};
    for (final t in _tools!) {
      groups.putIfAbsent(t.group, () => []).add(t);
    }
    return [
      const SizedBox(height: 8),
      Text('Free checks from Sahdev Cloud. Type something above for a full checkup, or try one on its example.', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
      for (final g in groups.entries) ...[
        SdSectionTitle(g.key),
        SdPanel(children: [
          for (final t in g.value)
            SdRow(
              key: Key('tool-${t.key}'),
              onTap: () => _addOne(t),
              child: Row(children: [
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(t.label, style: context.tt.titleSmall),
                    if (t.about.isNotEmpty) Text(t.about, style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
                  ]),
                ),
                const Icon(Icons.chevron_right_rounded),
              ]),
            ),
        ]),
      ],
    ];
  }

  List<Widget> _report() {
    final s = _subject!;
    final c = context.sd;
    final done = _cards.where((x) => x.run != null).toList();
    final tones = done.map((x) => x.run!.ok ? verdict(x.tool.key, (x.run!.answer as Map).cast<String, dynamic>(), x.options).$1 : SdTone.bad).toList();
    final more = _tools!.where((t) => toolFits(t, s) && !_cards.any((x) => x.tool.key == t.key)).toList();
    return [
      const SizedBox(height: 16),
      Row(children: [
        Expanded(child: Text(s.name, style: context.tt.titleLarge, overflow: TextOverflow.ellipsis)),
        if (done.length < _cards.length)
          Text('${done.length} of ${_cards.length}', style: SdText.mono(context, color: c.mute))
        else ...[
          if (tones.contains(SdTone.bad)) SdPill('${tones.where((t) => t == SdTone.bad).length} need a look', tone: SdTone.bad),
          if (!tones.contains(SdTone.bad) && tones.contains(SdTone.warn)) SdPill('${tones.where((t) => t == SdTone.warn).length} to improve', tone: SdTone.warn),
          if (!tones.contains(SdTone.bad) && !tones.contains(SdTone.warn) && tones.isNotEmpty) const SdPill('Looks good', tone: SdTone.ok),
        ],
      ]),
      if (done.length < _cards.length) ...[const SizedBox(height: 8), LinearProgressIndicator(value: _cards.isEmpty ? null : done.length / _cards.length, minHeight: 2)],
      const SizedBox(height: 12),
      for (final card in _cards) Padding(padding: const EdgeInsets.only(bottom: 10), child: _cardView(card)),
      if (more.isNotEmpty) ...[
        const SdSectionTitle('More checks'),
        Wrap(spacing: 8, runSpacing: 8, children: [
          for (final t in more) ActionChip(key: Key('tool-more-${t.key}'), label: Text(t.label), onPressed: () => _addOne(t)),
        ]),
      ],
    ];
  }

  Widget _cardView(_Card card) {
    final c = context.sd;
    final run = card.run;
    final answer = run?.answer is Map ? (run!.answer as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final (tone, line) = run == null
        ? (SdTone.neutral, 'Checking…')
        : run.ok
            ? verdict(card.tool.key, answer, card.options)
            : (SdTone.bad, run.error.isEmpty ? 'The check failed.' : run.error);
    final colors = SdToneColors.of(context, tone);
    return SdPanel(children: [
      SdRow(
        key: Key('tool-card-${card.tool.key}'),
        onTap: run == null ? null : () => setState(() => card.open = !card.open),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Padding(
            padding: const EdgeInsets.only(top: 4, right: 12),
            child: run == null
                ? const SizedBox(width: 10, height: 10, child: CircularProgressIndicator(strokeWidth: 2))
                : Container(width: 10, height: 10, decoration: BoxDecoration(color: colors.dot, shape: BoxShape.circle)),
          ),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                Expanded(child: Text(card.tool.label, style: context.tt.titleSmall)),
                if (run != null && run.ms > 0) Text(run.ms < 1000 ? '${run.ms} ms' : '${(run.ms / 1000).toStringAsFixed(1)} s', style: SdText.mono(context, size: 11, color: c.mute)),
              ]),
              const SizedBox(height: 2),
              Text(line, style: context.tt.bodyMedium!.copyWith(color: run == null ? c.mute : null)),
            ]),
          ),
          if (run != null) Icon(card.open ? Icons.expand_less_rounded : Icons.expand_more_rounded, color: c.mute),
        ]),
      ),
      if (card.tool.key == 'dns' && run != null)
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
          child: Wrap(spacing: 6, runSpacing: 6, children: [
            for (final type in _dnsTypes)
              ChoiceChip(
                key: Key('dns-type-$type'),
                label: Text(type),
                visualDensity: VisualDensity.compact,
                selected: (card.options['type'] ?? 'A').toUpperCase() == type,
                onSelected: (_) {
                  card.options = {...card.options, 'type': type};
                  card.open = true;
                  _runCard(card, _round);
                },
              ),
          ]),
        ),
      if (run != null && card.open)
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (run.ok || answer.isNotEmpty) Facts(shownPart(card.tool.key, answer)),
            Row(children: [
              TextButton.icon(onPressed: () => _runCard(card, _round), icon: const Icon(Icons.refresh_rounded, size: 18), label: const Text('Check again')),
              const Spacer(),
              if (run.ok)
                IconButton(
                  tooltip: 'Copy the answer',
                  icon: const Icon(Icons.copy_rounded, size: 18),
                  onPressed: () {
                    Clipboard.setData(ClipboardData(text: '${card.tool.label} for ${card.value}: $line'));
                    showSdSnack(context, 'Copied.');
                  },
                ),
            ]),
          ]),
        ),
    ]);
  }
}
