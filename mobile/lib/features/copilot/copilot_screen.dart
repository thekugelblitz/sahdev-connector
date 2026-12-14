import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../ui/sd_ui.dart';
import 'copilot_api.dart';
import 'copilot_cards.dart';
import 'copilot_orb.dart';

String _s(Object? v) => v == null ? '' : '$v';

/// Opens Copilot from the bottom bar's orb: it grows out of the orb's corner and fades in.
Route<void> copilotRoute() => PageRouteBuilder(
      transitionDuration: const Duration(milliseconds: 360),
      reverseTransitionDuration: const Duration(milliseconds: 260),
      pageBuilder: (_, __, ___) => const CopilotScreen(),
      transitionsBuilder: (context, a, _, child) {
        if (context.reduceMotion) return child;
        final curve = CurvedAnimation(parent: a, curve: Curves.easeOutCubic, reverseCurve: Curves.easeInCubic);
        return FadeTransition(
          opacity: curve,
          child: ScaleTransition(scale: Tween(begin: 0.92, end: 1.0).animate(curve), alignment: Alignment.bottomRight, child: child),
        );
      },
    );

/// The WHMCS admin area's Copilot on the phone: the same conversations and answers, records and
/// confirmed changes. What you type stays (per conversation, across restarts) until it is sent or
/// discarded, and the last conversation reopens where you left it.
class CopilotScreen extends StatefulWidget {
  const CopilotScreen({super.key});

  static const keyActive = 'copilot_active_uuid';
  static String draftKey(String uuid) => 'copilot_draft_${uuid.isEmpty ? 'new' : uuid}';

  @override
  State<CopilotScreen> createState() => _CopilotScreenState();
}

class _CopilotScreenState extends State<CopilotScreen> {
  final _input = TextEditingController();
  final _scroll = ScrollController();
  final _focus = FocusNode();
  SharedPreferences? _prefs;
  String _uuid = '';
  int _sessionId = 0;
  String _title = '';
  List<Map<String, dynamic>> _messages = [];
  bool _loading = true;
  bool _sending = false;
  String? _error;

  static const _ideas = [
    'Which tickets have waited longest for a reply?',
    'Unpaid invoices due this week',
    'Find the client with email …',
    'Services due to renew in the next 7 days',
  ];

  @override
  void initState() {
    super.initState();
    _input.addListener(_saveDraft);
    _start();
  }

  @override
  void dispose() {
    _input.removeListener(_saveDraft);
    _input.dispose();
    _scroll.dispose();
    _focus.dispose();
    super.dispose();
  }

  Future<void> _start() async {
    _prefs = await SharedPreferences.getInstance();
    final uuid = _prefs!.getString(CopilotScreen.keyActive) ?? '';
    await _open(uuid);
  }

  void _saveDraft() {
    final p = _prefs;
    if (p == null) return;
    final t = _input.text;
    t.trim().isEmpty ? p.remove(CopilotScreen.draftKey(_uuid)) : p.setString(CopilotScreen.draftKey(_uuid), t);
    setState(() {}); // send button and discard follow the text
  }

  void _restoreDraft() {
    final d = _prefs?.getString(CopilotScreen.draftKey(_uuid)) ?? '';
    _input.removeListener(_saveDraft);
    _input.value = TextEditingValue(text: d, selection: TextSelection.collapsed(offset: d.length));
    _input.addListener(_saveDraft);
  }

  Future<void> _open(String uuid) async {
    setState(() {
      _uuid = uuid;
      _sessionId = 0;
      _title = '';
      _messages = [];
      _error = null;
      _loading = uuid.isNotEmpty;
    });
    _restoreDraft();
    await _prefs?.setString(CopilotScreen.keyActive, uuid);
    if (uuid.isEmpty || !mounted) return;
    final res = await CopilotApi.history(context, uuid);
    if (!mounted || _uuid != uuid) return;
    setState(() {
      _loading = false;
      if (res.success) {
        _title = _s(res.data?['title']);
        _sessionId = int.tryParse(_s(res.data?['session_id'])) ?? 0;
        _messages = ((res.data?['messages'] as List?) ?? const []).whereType<Map>().map((m) => m.cast<String, dynamic>()).toList();
      } else {
        // A conversation removed elsewhere starts fresh instead of showing an error forever.
        _error = copilotWhy(res.message, 'Could not open that conversation.');
        _prefs?.remove(CopilotScreen.keyActive);
      }
    });
    _toEnd(jump: true);
  }

  void _toEnd({bool jump = false}) {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!_scroll.hasClients) return;
      final end = _scroll.position.maxScrollExtent;
      jump || context.reduceMotion ? _scroll.jumpTo(end) : _scroll.animateTo(end, duration: const Duration(milliseconds: 380), curve: Curves.easeOutCubic);
    });
  }

  Future<void> _send([String? text]) async {
    final msg = (text ?? _input.text).trim();
    if (msg.isEmpty || _sending) return;
    HapticFeedback.lightImpact();
    final draftOf = _uuid;
    setState(() {
      _sending = true;
      _error = null;
      _messages = [..._messages, {'role': 'user', 'text': msg}];
    });
    if (text == null) {
      _input.removeListener(_saveDraft);
      _input.clear();
      _input.addListener(_saveDraft);
      await _prefs?.remove(CopilotScreen.draftKey(draftOf));
    }
    _toEnd();
    if (!mounted) return;
    final res = await CopilotApi.send(context, _uuid, msg);
    if (!mounted) return;
    final d = res.data ?? const <String, dynamic>{};
    final uuid = _s(d['session_uuid']);
    setState(() {
      _sending = false;
      _sessionId = int.tryParse(_s(d['session_id'])) ?? _sessionId;
      if (uuid.isNotEmpty && uuid != _uuid) {
        _uuid = uuid;
        _prefs?.setString(CopilotScreen.keyActive, uuid);
      }
      if (res.success || _s(d['reply']).isNotEmpty) {
        _messages = [
          ..._messages,
          {
            'role': 'assistant',
            'text': _s(d['reply']).isEmpty ? _s(d['error']) : _s(d['reply']),
            'result_cards': d['result_cards'] ?? const [],
            'action_cards': d['action_cards'] ?? const [],
          },
        ];
      } else {
        _messages = [..._messages, {'role': 'assistant', 'text': copilotWhy(res.message, 'Copilot could not answer.'), 'failed': msg}];
      }
    });
    _toEnd();
  }

  Future<Map<String, dynamic>?> _execute(Map<String, dynamic> card, String password) async {
    final res = await CopilotApi.execute(context, {...card, if (_s(card['session_id']).isEmpty) 'session_id': '$_sessionId'}, password);
    if (!res.success && res.data == null) {
      if (mounted) showSdSnack(context, res.message ?? 'It did not run.', error: true);
      return null;
    }
    return {...?res.data, if (!res.success) 'message': res.message};
  }

  Future<Map<String, dynamic>?> _rollback(int id) async {
    final res = await CopilotApi.rollback(context, id);
    if (!res.success && res.data == null) {
      if (mounted) showSdSnack(context, res.message ?? 'Could not roll back.', error: true);
      return null;
    }
    return {...?res.data, if (!res.success) 'message': res.message};
  }

  Future<void> _discard() async {
    HapticFeedback.selectionClick();
    _input.clear();
  }

  Future<void> _history() async {
    final picked = await showSdSheet<String>(context, expand: true, builder: (_) => _HistorySheet(current: _uuid));
    if (picked == null || !mounted) return;
    await _open(picked == '__new__' ? '' : picked);
    if (picked == '__new__') _focus.requestFocus();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final empty = !_loading && _messages.isEmpty;
    return Scaffold(
      backgroundColor: c.paper,
      appBar: AppBar(
        titleSpacing: 0,
        title: Row(children: [
          CopilotOrb(size: 28, busy: _sending),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
              const Text('Copilot'),
              AnimatedSwitcher(
                duration: const Duration(milliseconds: 220),
                child: Text(
                  _sending ? 'Thinking…' : (_title.isEmpty ? 'Your WHMCS assistant' : _title),
                  key: ValueKey(_sending ? 'busy' : _title),
                  style: context.tt.bodySmall?.copyWith(color: c.mute),
                  overflow: TextOverflow.ellipsis,
                ),
              ),
            ]),
          ),
        ]),
        actions: [
          IconButton(key: const Key('copilot-history'), tooltip: 'Conversations', icon: const Icon(Icons.history_rounded), onPressed: _history),
          IconButton(
            key: const Key('copilot-new'),
            tooltip: 'New conversation',
            icon: const Icon(Icons.edit_square),
            onPressed: _uuid.isEmpty && _messages.isEmpty ? null : () => _open('').then((_) => _focus.requestFocus()),
          ),
        ],
      ),
      body: Column(children: [
        Expanded(
          child: _loading
              ? const SdLoadingList()
              : AnimatedSwitcher(
                  duration: const Duration(milliseconds: 260),
                  child: empty
                      ? _Welcome(key: const ValueKey('welcome'), ideas: _ideas, error: _error, onIdea: (t) => _send(t))
                      : ListView.builder(
                          key: ValueKey('chat-$_uuid'),
                          controller: _scroll,
                          padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
                          itemCount: _messages.length + (_sending ? 1 : 0),
                          itemBuilder: (context, i) {
                            if (i >= _messages.length) return const _Thinking();
                            final m = _messages[i];
                            return SdEnter(
                              key: ValueKey('m$i-${m['id'] ?? ''}'),
                              child: _Bubble(
                                message: m,
                                onNext: (p) => _send(p),
                                onRetry: m['failed'] != null ? () => _send(_s(m['failed'])) : null,
                                onExecute: _execute,
                                onRollback: _rollback,
                              ),
                            );
                          },
                        ),
                ),
        ),
        _Composer(
          controller: _input,
          focus: _focus,
          sending: _sending,
          onSend: () => _send(),
          onDiscard: _discard,
        ),
      ]),
    );
  }
}

class _Welcome extends StatelessWidget {
  final List<String> ideas;
  final String? error;
  final void Function(String) onIdea;
  const _Welcome({super.key, required this.ideas, this.error, required this.onIdea});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return ListView(padding: const EdgeInsets.fromLTRB(24, 48, 24, 24), children: [
      const Center(child: CopilotOrb(size: 88)),
      const SizedBox(height: 24),
      Text('How can I help?', textAlign: TextAlign.center, style: context.tt.headlineSmall),
      const SizedBox(height: 8),
      Text('Ask about tickets, clients, services and invoices, or ask me to change something. I show every change before it runs.',
          textAlign: TextAlign.center, style: context.tt.bodyMedium?.copyWith(color: c.mute)),
      if (error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(error!, textAlign: TextAlign.center, style: context.tt.bodySmall?.copyWith(color: c.bad))),
      const SizedBox(height: 24),
      for (final idea in ideas)
        SdEnter(
          child: Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Material(
              color: c.surface,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14), side: BorderSide(color: c.line)),
              child: InkWell(
                borderRadius: BorderRadius.circular(14),
                onTap: idea.contains('…') ? null : () => onIdea(idea),
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
                  child: Row(children: [
                    Icon(Icons.auto_awesome_rounded, size: 18, color: c.rust),
                    const SizedBox(width: 12),
                    Expanded(child: Text(idea, style: context.tt.bodyMedium)),
                  ]),
                ),
              ),
            ),
          ),
        ),
    ]);
  }
}

class _Bubble extends StatelessWidget {
  final Map<String, dynamic> message;
  final void Function(String) onNext;
  final VoidCallback? onRetry;
  final Future<Map<String, dynamic>?> Function(Map<String, dynamic>, String) onExecute;
  final Future<Map<String, dynamic>?> Function(int) onRollback;
  const _Bubble({required this.message, required this.onNext, this.onRetry, required this.onExecute, required this.onRollback});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final text = _s(message['text']);
    if (message['role'] == 'user') {
      return Align(
        alignment: Alignment.centerRight,
        child: Container(
          margin: const EdgeInsets.only(left: 48, top: 6, bottom: 6),
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
          decoration: BoxDecoration(
            color: c.btn,
            borderRadius: const BorderRadius.only(topLeft: Radius.circular(18), topRight: Radius.circular(18), bottomLeft: Radius.circular(18), bottomRight: Radius.circular(6)),
          ),
          child: SelectableText(text, style: context.tt.bodyMedium?.copyWith(color: Colors.white)),
        ),
      );
    }
    final results = ((message['result_cards'] as List?) ?? const []).whereType<Map>().toList();
    final actions = ((message['action_cards'] as List?) ?? const []).whereType<Map>().toList();
    return Padding(
      padding: const EdgeInsets.only(top: 8, bottom: 8, right: 8),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        const Padding(padding: EdgeInsets.only(top: 2), child: CopilotOrb(size: 22, still: true)),
        const SizedBox(width: 10),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            if (text.isNotEmpty) CopilotMarkdown(text),
            for (final r in results) CopilotRecordsCard(card: r.cast<String, dynamic>(), onNext: onNext),
            for (final a in actions) CopilotActionCard(card: a.cast<String, dynamic>(), onExecute: onExecute, onRollback: onRollback),
            if (onRetry != null) TextButton.icon(onPressed: onRetry, icon: const Icon(Icons.refresh_rounded, size: 18), label: const Text('Try again')),
            if (text.isNotEmpty)
              Align(
                alignment: Alignment.centerLeft,
                child: IconButton(
                  visualDensity: VisualDensity.compact,
                  tooltip: 'Copy',
                  iconSize: 16,
                  color: c.mute,
                  icon: const Icon(Icons.copy_rounded),
                  onPressed: () {
                    Clipboard.setData(ClipboardData(text: text));
                    showSdSnack(context, 'Copied');
                  },
                ),
              ),
          ]),
        ),
      ]),
    );
  }
}

class _Thinking extends StatelessWidget {
  const _Thinking();

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 10),
      child: Row(children: [
        const CopilotOrb(size: 22, busy: true),
        const SizedBox(width: 10),
        Text('Thinking…', style: context.tt.bodyMedium?.copyWith(color: c.mute)),
      ]),
    );
  }
}

class _Composer extends StatelessWidget {
  final TextEditingController controller;
  final FocusNode focus;
  final bool sending;
  final VoidCallback onSend;
  final VoidCallback onDiscard;
  const _Composer({required this.controller, required this.focus, required this.sending, required this.onSend, required this.onDiscard});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final has = controller.text.trim().isNotEmpty;
    return SdGlass(
      color: c.paper,
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 10),
          child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
            Expanded(
              child: AnimatedContainer(
                duration: const Duration(milliseconds: 200),
                decoration: BoxDecoration(
                  color: c.surface,
                  borderRadius: BorderRadius.circular(22),
                  border: Border.all(color: focus.hasFocus ? c.btn.withValues(alpha: 0.6) : c.line),
                ),
                child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
                  Expanded(
                    child: TextField(
                      key: const Key('copilot-input'),
                      controller: controller,
                      focusNode: focus,
                      minLines: 1,
                      maxLines: 6,
                      textCapitalization: TextCapitalization.sentences,
                      decoration: const InputDecoration(
                        hintText: 'Ask Copilot',
                        border: InputBorder.none,
                        enabledBorder: InputBorder.none,
                        focusedBorder: InputBorder.none,
                        filled: false,
                        contentPadding: EdgeInsets.fromLTRB(16, 12, 8, 12),
                      ),
                    ),
                  ),
                  AnimatedSwitcher(
                    duration: const Duration(milliseconds: 180),
                    child: has
                        ? IconButton(key: const Key('copilot-discard'), tooltip: 'Discard', icon: Icon(Icons.close_rounded, color: c.mute), onPressed: onDiscard)
                        : const SizedBox(width: 8),
                  ),
                ]),
              ),
            ),
            const SizedBox(width: 8),
            AnimatedScale(
              scale: has && !sending ? 1 : 0.88,
              duration: const Duration(milliseconds: 200),
              curve: Curves.easeOutBack,
              child: IconButton.filled(
                key: const Key('copilot-send'),
                tooltip: 'Send',
                style: IconButton.styleFrom(
                  backgroundColor: c.btn,
                  foregroundColor: Colors.white,
                  disabledBackgroundColor: c.btn.withValues(alpha: 0.35),
                  disabledForegroundColor: Colors.white,
                  fixedSize: const Size(48, 48),
                ),
                icon: const Icon(Icons.arrow_upward_rounded),
                onPressed: has && !sending ? onSend : null,
              ),
            ),
          ]),
        ),
      ),
    );
  }
}

/// Past conversations, newest first. Swipe one away to remove it from your list.
class _HistorySheet extends StatefulWidget {
  final String current;
  const _HistorySheet({required this.current});

  @override
  State<_HistorySheet> createState() => _HistorySheetState();
}

class _HistorySheetState extends State<_HistorySheet> {
  List<Map<String, dynamic>>? _items;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final res = await CopilotApi.sessions(context);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : copilotWhy(res.message, 'Could not load your conversations.');
      _items = ((res.data?['sessions'] as List?) ?? const []).whereType<Map>().map((m) => m.cast<String, dynamic>()).toList();
    });
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final items = _items;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Padding(
        padding: const EdgeInsets.fromLTRB(20, 0, 12, 8),
        child: Row(children: [
          Expanded(child: Text('Conversations', style: context.tt.titleMedium)),
          FilledButton.icon(
            key: const Key('copilot-history-new'),
            onPressed: () => Navigator.pop(context, '__new__'),
            style: FilledButton.styleFrom(backgroundColor: c.btn, foregroundColor: Colors.white),
            icon: const Icon(Icons.add_rounded, size: 18),
            label: const Text('New'),
          ),
        ]),
      ),
      Expanded(
        child: items == null
            ? const SdLoadingList()
            : items.isEmpty
                ? SdMessage(icon: Icons.forum_outlined, title: _error ?? 'No conversations yet', message: _error == null ? 'Ask Copilot something to start one.' : null, error: _error != null)
                : ListView.builder(
                    itemCount: items.length,
                    itemBuilder: (context, i) {
                      final s = items[i];
                      final uuid = _s(s['session_uuid']);
                      return Dismissible(
                        key: ValueKey(uuid),
                        direction: DismissDirection.endToStart,
                        background: Container(color: c.bad, alignment: Alignment.centerRight, padding: const EdgeInsets.only(right: 24), child: Icon(Icons.delete_outline_rounded, color: c.onBad)),
                        confirmDismiss: (_) => showSdConfirm(context, title: 'Remove conversation?', message: 'It leaves your list. Changes it made stay in the journal.', confirmLabel: 'Remove', destructive: true),
                        onDismissed: (_) {
                          setState(() => items.removeAt(i));
                          CopilotApi.delete(context, uuid);
                          SharedPreferences.getInstance().then((p) => p.remove(CopilotScreen.draftKey(uuid)));
                        },
                        child: ListTile(
                          selected: uuid == widget.current,
                          leading: const CopilotOrb(size: 26, still: true),
                          title: Text(_s(s['title']), maxLines: 1, overflow: TextOverflow.ellipsis),
                          subtitle: Text(_s(s['preview']), maxLines: 2, overflow: TextOverflow.ellipsis),
                          onTap: () => Navigator.pop(context, uuid),
                        ),
                      );
                    },
                  ),
      ),
    ]);
  }
}
