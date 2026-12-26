import 'dart:typed_data';

import 'package:material_ui/material_ui.dart';
import '../../services/picture_draft.dart';
import '../../ui/sd_ui.dart';
import '../../widgets/pictures.dart';
import 'cloud_chat.dart';
import 'cloud_chat_api.dart';
import 'cloud_chat_list_screen.dart' show cloudChatTone;
import 'cloud_chat_state.dart';

/// One Sahdev Chat chat: visitor, AI, staff, system and lookup lines, Verified, and Reply, Take over,
/// Hand back and Close. Refreshed every 5 seconds while open.
class CloudChatThreadScreen extends StatefulWidget {
  final CloudChatPairing pairing;
  final int chatId;
  @visibleForTesting
  final CloudChatApi? api;
  const CloudChatThreadScreen({super.key, required this.pairing, required this.chatId, this.api});

  @override
  State<CloudChatThreadScreen> createState() => _CloudChatThreadScreenState();
}

class _CloudChatThreadScreenState extends State<CloudChatThreadScreen> with WidgetsBindingObserver {
  late final CloudChatThreadState _state = CloudChatThreadState(widget.api ?? widget.pairing.api(), widget.chatId)..addListener(_changed);
  final _reply = TextEditingController();
  final _pictures = PictureDraft();
  bool _leaving = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _state.load();
    _state.startPolling();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _state.dispose();
    _reply.dispose();
    _pictures.dispose();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState s) {
    if (s == AppLifecycleState.resumed) {
      _state.load();
      _state.startPolling();
    } else if (s == AppLifecycleState.paused) {
      _state.stopPolling();
    }
  }

  void _changed() {
    if (!mounted || _leaving) return;
    if (_state.signedOut) {
      _leaving = true;
      CloudChat.signedOut(context);
      return;
    }
    if (_state.notFound) {
      _leaving = true;
      showSdSnack(context, 'That chat is no longer here.', error: true);
      Navigator.of(context).maybePop();
      return;
    }
    setState(() {});
  }

  Future<void> _send() async {
    final text = _reply.text.trim();
    if (text.isEmpty && _pictures.isEmpty) return;
    if (text.length > 4000) {
      showSdSnack(context, 'A reply can be at most 4000 characters.', error: true);
      return;
    }
    // Each picture is its own message; one that was taken leaves the box, so a retry never sends it twice.
    while (!_pictures.isEmpty) {
      if (!await _state.sendPicture(_pictures.items.first)) {
        if (mounted && _state.error != null) showSdSnack(context, _state.error!, error: true);
        return;
      }
      if (!mounted) return;
      _pictures.removeAt(0);
    }
    if (text.isEmpty) return;
    if (await _state.act('reply', body: text)) {
      _reply.clear();
    } else if (mounted && _state.error != null) {
      showSdSnack(context, _state.error!, error: true);
    }
  }

  Future<void> _do(String action) async {
    if (action == 'close') {
      final ok = await showSdConfirm(
        context,
        title: 'Close this chat?',
        message: 'Nobody is assigned any more. If the visitor writes again, the AI answers.',
        confirmLabel: 'Close chat',
      );
      if (!ok) return;
    }
    if (!await _state.act(action) && mounted && _state.error != null) {
      showSdSnack(context, _state.error!, error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final chat = _state.chat;
    return Scaffold(
      appBar: AppBar(
        toolbarHeight: 64,
        title: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(chat == null ? 'Chat' : CloudChat.visitor(chat.name), maxLines: 1, overflow: TextOverflow.ellipsis),
          if (chat != null && chat.bubble.isNotEmpty) Text(chat.test ? '${chat.bubble} · test' : chat.bubble, style: SdText.mono(context, color: c.mute)),
        ]),
        actions: [
          if (chat != null)
            PopupMenuButton<String>(
              key: const Key('cloud-thread-menu'),
              enabled: !_state.busy,
              onSelected: _do,
              itemBuilder: (_) => [
                if (chat.status != 'staff') const PopupMenuItem(value: 'take', child: Text('Take over')),
                if (chat.status == 'staff' || chat.status == 'waiting') const PopupMenuItem(value: 'release', child: Text('Hand back to AI')),
                if (chat.status != 'closed') const PopupMenuItem(value: 'close', child: Text('Close chat')),
              ],
            ),
        ],
      ),
      body: chat == null
          ? (_state.error != null
              ? SdMessage(icon: Icons.cloud_off_rounded, title: 'The chat did not load', message: _state.error, error: true, actionLabel: 'Try again', onAction: _state.load)
              : const SdLoadingList())
          : Column(children: [
              _Header(chat: chat),
              Expanded(
                child: ListView.builder(
                  reverse: true,
                  padding: const EdgeInsets.fromLTRB(12, 12, 12, 12),
                  itemCount: chat.messages.length,
                  itemBuilder: (_, i) => _Line(chat.messages[chat.messages.length - 1 - i], loadPicture: _state.api.picture),
                ),
              ),
              if (chat.status != 'staff' && chat.status != 'closed')
                Padding(
                  padding: const EdgeInsets.fromLTRB(12, 0, 12, 6),
                  child: Row(children: [
                    Expanded(
                      child: OutlinedButton.icon(
                        key: const Key('cloud-take'),
                        onPressed: _state.busy ? null : () => _do('take'),
                        icon: const Icon(Icons.pan_tool_alt_outlined, size: 18),
                        label: const Text('Take over'),
                      ),
                    ),
                  ]),
                ),
              PictureTray(draft: _pictures),
              _composer(),
            ]),
    );
  }

  Widget _composer() {
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(4, 4, 8, 8),
        child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
          IconButton(
            key: const Key('cloud-add-picture'),
            tooltip: 'Add a picture',
            onPressed: _state.busy ? null : () => addPictures(context, _pictures),
            icon: const Icon(Icons.add_photo_alternate_outlined),
          ),
          Expanded(
            child: TextField(
              key: const Key('cloud-reply'),
              controller: _reply,
              minLines: 1,
              maxLines: 5,
              maxLength: 4000,
              buildCounter: (_, {required currentLength, required isFocused, maxLength}) => null,
              textCapitalization: TextCapitalization.sentences,
              decoration: const InputDecoration(hintText: 'Reply to the visitor'),
            ),
          ),
          const SizedBox(width: 6),
          IconButton.filled(
            key: const Key('cloud-send'),
            tooltip: 'Send',
            onPressed: _state.busy ? null : _send,
            icon: _state.busy
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                : const Icon(Icons.send_rounded),
          ),
        ]),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  final CloudChatThread chat;
  const _Header({required this.chat});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 10),
      decoration: BoxDecoration(border: Border(bottom: BorderSide(color: c.line))),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Wrap(spacing: 6, runSpacing: 4, children: [
          SdPill(CloudChat.statusLabel(chat.status), tone: cloudChatTone(chat.status)),
          chat.verified
              ? const SdPill('Verified', key: Key('cloud-verified'), tone: SdTone.ok)
              : const SdPill('Not verified', key: Key('cloud-not-verified'), dot: false),
          if (chat.assignee != null) SdPill(chat.assignee!, dot: false),
        ]),
        if (chat.email != null || chat.pageUrl != null) const SizedBox(height: 6),
        if (chat.email != null) SelectableText(chat.email!, style: SdText.mono(context, color: c.soft)),
        if (chat.pageUrl != null) Text(chat.pageUrl!, maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context, color: c.mute)),
      ]),
    );
  }
}

/// One line of the chat. Visitor on the left, staff on the right, AI on the left with its label;
/// system and lookup lines (any other author) in the middle as notes. Bodies are plain text.
class _Line extends StatelessWidget {
  final CloudChatMessage m;
  final Future<Uint8List?> Function(String url) loadPicture;
  const _Line(this.m, {required this.loadPicture});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final when = CloudChat.when(m.at);
    if (m.author != 'visitor' && m.author != 'ai' && m.author != 'staff') {
      final lookup = m.author != 'system';
      return Padding(
        key: Key('line-${m.author}-${m.id}'),
        padding: const EdgeInsets.symmetric(vertical: 6, horizontal: 24),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
          decoration: lookup ? BoxDecoration(color: c.sand, borderRadius: BorderRadius.circular(10), border: Border.all(color: c.line)) : null,
          child: Column(children: [
            if (lookup) Text(m.author == 'lookup' ? 'Lookup' : m.author, style: SdText.mono(context, size: 11, color: c.mute)),
            SelectableText(m.body, textAlign: TextAlign.center, style: context.tt.bodySmall?.copyWith(color: c.mute)),
          ]),
        ),
      );
    }
    final staff = m.author == 'staff';
    final ai = m.author == 'ai';
    final label = staff ? (m.by ?? 'Staff') : ai ? (m.model == null ? 'AI' : 'AI · ${m.model}') : 'Visitor';
    return Align(
      key: Key('line-${m.author}-${m.id}'),
      alignment: staff ? Alignment.centerRight : Alignment.centerLeft,
      child: ConstrainedBox(
        constraints: BoxConstraints(maxWidth: MediaQuery.sizeOf(context).width * 0.8),
        child: Container(
          margin: const EdgeInsets.symmetric(vertical: 4),
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 8),
          decoration: BoxDecoration(
            color: staff ? c.peach : ai ? c.sand : c.surface,
            borderRadius: BorderRadius.circular(14),
            border: Border.all(color: c.line),
          ),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(when.isEmpty ? label : '$label · $when', style: SdText.mono(context, size: 11, color: c.mute)),
            const SizedBox(height: 2),
            // Keyed by message: the link changes on refresh, the picture does not.
            if (m.picture != null)
              PictureThumb(key: ValueKey('cloud-pic-${m.id}'), load: () => loadPicture(m.picture!))
            else
              SelectableText(m.body, style: context.tt.bodyMedium?.copyWith(color: c.fg)),
          ]),
        ),
      ),
    );
  }
}
