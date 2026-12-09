import 'dart:async';

import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'changes_screen.dart';
import 'fix_cards.dart';
import 'fix_chat_api.dart';

/// Staff type a site or a problem; Sahdev looks inside the customer's hosting account and answers with
/// fix cards. Nothing changes until someone presses Apply (or the customer approves an offer). The chat
/// lives in WHMCS, so colleagues see the same messages; this screen asks for new ones every few seconds.
class FixChatScreen extends StatefulWidget {
  /// A chat to open (from a change); null starts a new one.
  final String? chatUuid;

  const FixChatScreen({super.key, this.chatUuid});

  @override
  State<FixChatScreen> createState() => _FixChatScreenState();
}

class _FixChatScreenState extends State<FixChatScreen> {
  final _input = TextEditingController();
  final _scroll = ScrollController();
  final List<Map<String, dynamic>> _messages = [];
  late String? _chatUuid = widget.chatUuid;
  bool _sending = false;
  bool _polling = false;
  String? _error;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    if (_chatUuid != null) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _poll());
      _startPolling();
    }
  }

  @override
  void dispose() {
    _timer?.cancel();
    _input.dispose();
    _scroll.dispose();
    super.dispose();
  }

  void _startPolling() => _timer ??= Timer.periodic(const Duration(seconds: 4), (_) => _poll());

  int get _lastId => _messages.fold<int>(0, (m, x) {
        final id = int.tryParse('${x['id']}') ?? 0;
        return id > m ? id : m;
      });

  /// Adds new messages and replaces ones already shown (same id).
  void _merge(Iterable<dynamic> list) {
    for (final raw in list) {
      if (raw is! Map) continue;
      final m = Map<String, dynamic>.from(raw);
      final i = _messages.indexWhere((x) => '${x['id']}' == '${m['id']}');
      if (i >= 0) {
        _messages[i] = m;
      } else {
        _messages.add(m);
      }
    }
  }

  void _toEnd() => WidgetsBinding.instance.addPostFrameCallback((_) {
        if (_scroll.hasClients) {
          _scroll.animateTo(_scroll.position.maxScrollExtent, duration: const Duration(milliseconds: 250), curve: Curves.easeOut);
        }
      });

  Future<void> _poll() async {
    final uuid = _chatUuid;
    if (uuid == null || _polling) return;
    _polling = true;
    final res = await FixChatApi.poll(context, uuid, _lastId);
    _polling = false;
    if (!mounted) return;
    if (!res.success) {
      if (_messages.isEmpty) setState(() => _error = res.message ?? 'Could not load this chat.');
      return;
    }
    final list = (res.data?['messages'] as List?) ?? const [];
    if (list.isEmpty && _error == null) return;
    setState(() {
      _error = null;
      _merge(list);
    });
    _toEnd();
  }

  Future<void> _send() async {
    final text = _input.text.trim();
    if (text.isEmpty || _sending) return;
    setState(() => _sending = true);
    _toEnd();
    final res = await FixChatApi.send(context, text, chatUuid: _chatUuid);
    if (!mounted) return;
    final uuid = '${res.data?['chat_uuid'] ?? ''}';
    setState(() {
      _sending = false;
      if (!res.success) return;
      _input.clear();
      if (uuid.isNotEmpty) _chatUuid = uuid;
      _merge((res.data?['messages'] as List?) ?? const []);
    });
    if (!res.success) {
      showSdSnack(context, res.message ?? 'Could not send it.', error: true);
      return;
    }
    if (_chatUuid != null) _startPolling();
    _toEnd();
  }

  void _added(Map<String, dynamic> message) {
    setState(() => _merge([message]));
    _toEnd();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final canSend = !_sending && _input.text.trim().isNotEmpty;
    return Scaffold(
      appBar: AppBar(title: const Text('Fix chat'), actions: [
        IconButton(
          tooltip: 'Changes',
          icon: const Icon(Icons.history),
          onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ChangesScreen())),
        ),
      ]),
      body: SafeArea(
        child: Column(children: [
          Expanded(child: _body()),
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 8, 10, 10),
            child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
              Expanded(
                child: TextField(
                  key: const Key('fix-chat-input'),
                  controller: _input,
                  minLines: 1,
                  maxLines: 5,
                  textCapitalization: TextCapitalization.sentences,
                  style: context.tt.bodyLarge,
                  onChanged: (_) => setState(() {}),
                  decoration: InputDecoration(
                    hintText: 'A site or a problem',
                    fillColor: c.paper,
                    contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                    border: OutlineInputBorder(borderRadius: BorderRadius.circular(22), borderSide: BorderSide(color: c.line2)),
                    enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(22), borderSide: BorderSide(color: c.line2)),
                    focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(22), borderSide: BorderSide(color: c.brand, width: 1.6)),
                  ),
                ),
              ),
              const SizedBox(width: 8),
              Container(
                width: 48,
                height: 48,
                decoration: BoxDecoration(color: canSend ? c.btn : c.line, shape: BoxShape.circle),
                child: IconButton(
                  tooltip: 'Send',
                  onPressed: canSend ? _send : null,
                  icon: _sending
                      ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                      : Icon(Icons.send_rounded, size: 20, color: canSend ? Colors.white : c.mute),
                ),
              ),
            ]),
          ),
        ]),
      ),
    );
  }

  Widget _body() {
    // In a list, so a short screen with the keyboard open scrolls instead of overflowing.
    if (_messages.isEmpty && _error != null) {
      return ListView(children: [
        SdMessage(icon: Icons.error_outline, title: 'Could not load', message: _error, actionLabel: 'Try again', onAction: _poll, error: true),
      ]);
    }
    if (_messages.isEmpty && !_sending) {
      return ListView(children: [
        if (_chatUuid != null)
          const SdLoadingList(rows: 3, padding: EdgeInsets.all(16))
        else
          const SdMessage(
            icon: Icons.build_circle_outlined,
            title: 'What needs fixing?',
            message: 'Type a site or a problem, like "example.com shows error 500". Sahdev looks inside the customer\'s '
                'hosting account and suggests fixes. Nothing changes until you press Apply.',
          ),
      ]);
    }
    return ListView(controller: _scroll, padding: const EdgeInsets.fromLTRB(12, 12, 12, 12), children: [
      for (final m in _messages) _Message(message: m, chatUuid: _chatUuid ?? '', onMessage: _added),
      if (_sending)
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 8),
          child: Row(children: [
            const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)),
            const SizedBox(width: 10),
            Text('Sahdev is looking…', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
          ]),
        ),
    ]);
  }
}

/// One message: a line from staff (right), Sahdev (left) or the system (middle), then its cards.
class _Message extends StatelessWidget {
  final Map<String, dynamic> message;
  final String chatUuid;
  final ValueChanged<Map<String, dynamic>> onMessage;

  const _Message({required this.message, required this.chatUuid, required this.onMessage});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final role = '${message['role'] ?? ''}';
    final text = '${message['text'] ?? ''}';
    final cards = [for (final x in (message['cards'] as List?) ?? const []) if (x is Map) Map<String, dynamic>.from(x)];
    final meta = ['${message['name'] ?? ''}', fixTime(message['at'])].where((v) => v.isNotEmpty).join(' · ');
    final mine = role == 'admin';
    final dark = Theme.of(context).brightness == Brightness.dark;

    final Widget line;
    if (role == 'system') {
      line = Padding(
        padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 4),
        child: Text([text, if (meta.isNotEmpty) meta].join(' · '),
            textAlign: TextAlign.center, style: context.tt.bodySmall!.copyWith(color: c.mute)),
      );
    } else {
      final bg = mine ? (dark ? c.ink3 : c.ink) : c.sand;
      final fg = mine ? c.cream : c.fg;
      line = Align(
        alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
        child: ConstrainedBox(
          constraints: BoxConstraints(maxWidth: MediaQuery.sizeOf(context).width * 0.82),
          child: Container(
            padding: const EdgeInsets.fromLTRB(14, 10, 14, 10),
            decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(18), border: Border.all(color: mine ? bg : c.line)),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              if (meta.isNotEmpty) Text(meta, style: context.tt.labelSmall!.copyWith(color: mine ? c.creamMute : c.mute)),
              if (text.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 2), child: Text(text, style: context.tt.bodyMedium!.copyWith(color: fg))),
            ]),
          ),
        ),
      );
    }

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (text.isNotEmpty || role != 'system') line,
        for (final card in cards)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: card['type'] == 'change'
                ? SdPanel(children: [ChangeCard(key: ValueKey('change-${card['op_id']}'), card: card)])
                : card['type'] == 'fix'
                    ? FixCard(key: ValueKey('fix-${card['key']}'), card: card, chatUuid: chatUuid, onMessage: onMessage)
                    : const SizedBox.shrink(),
          ),
      ]),
    );
  }
}
