import 'dart:async';

import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../models/chat_message.dart';
import '../providers/auth_provider.dart';
import '../providers/chat_provider.dart';
import '../services/audio_service.dart';
import '../services/background_service.dart';
import '../services/draft_store.dart';
import '../services/picture_draft.dart';
import '../ui/sd_ui.dart';
import '../widgets/canned_responses_sheet.dart';
import '../widgets/client_details_sheet.dart';
import '../widgets/message_bubble.dart';
import '../widgets/pictures.dart';
import '../widgets/sneak_peek_bar.dart';

/// One live chat. The AI answers until staff take over; staff can reply at any time
/// (sending a reply takes over), ask the AI for a suggested reply, or use saved replies.
class ChatScreen extends StatefulWidget {
  final int sessionId;
  final String sessionUuid;
  final String clientName;
  final bool initialTakenOver;
  final int? clientId;

  const ChatScreen({
    super.key,
    required this.sessionId,
    required this.sessionUuid,
    required this.clientName,
    required this.initialTakenOver,
    this.clientId,
  });

  @override
  State<ChatScreen> createState() => _ChatScreenState();
}

class _ChatScreenState extends State<ChatScreen> {
  final _textController = TextEditingController();
  final _textFocus = FocusNode();
  final _pictures = PictureDraft();
  final _scrollController = ScrollController();
  String _cannedQuery = '';
  String? _suggestion;
  bool _hasInitialScrolled = false;
  int _lastMessageCount = 0;
  late final ChatProvider _chat;
  late final DraftBinding _draft;

  @override
  void initState() {
    super.initState();
    _chat = Provider.of<ChatProvider>(context, listen: false);
    BackgroundService().silenceCurrentAlert(widget.sessionId);
    AudioService().stopAlertRing();
    _textController.addListener(_onTextChanged);
    _pictures.addListener(() => setState(() {})); // a picture alone can be sent
    // What staff were writing, and the AI suggestion, come back when the chat is opened again.
    _draft = DraftStore.bind(_textController, DraftStore.chatReply(widget.sessionId));
    DraftStore.text(DraftStore.chatAi(widget.sessionId)).then((saved) {
      if (mounted && saved.isNotEmpty && _suggestion == null) setState(() => _suggestion = saved);
    });
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final auth = Provider.of<AuthProvider>(context, listen: false);
      if (auth.baseUrl != null && auth.token != null) {
        Provider.of<ChatProvider>(context, listen: false).openSession(
          sessionId: widget.sessionId,
          baseUrl: auth.baseUrl!,
          token: auth.token!,
          initialTakenOver: widget.initialTakenOver,
          clientId: widget.clientId,
        );
      }
    });
  }

  @override
  void dispose() {
    // Stop the 1.8 s chat poll once the chat is closed (it used to keep running in the background).
    _chat.closeSession(sessionId: widget.sessionId);
    _draft.dispose();
    _textController.removeListener(_onTextChanged);
    _textController.dispose();
    _textFocus.dispose();
    _pictures.dispose();
    _scrollController.dispose();
    super.dispose();
  }

  void _onTextChanged() {
    final text = _textController.text;
    final q = text.startsWith('/') && !text.contains(' ') ? text.toLowerCase() : '';
    // Rebuild for the shortcut list and the send button state.
    setState(() => _cannedQuery = q);
  }

  void _setSuggestion(String? text) {
    setState(() => _suggestion = text);
    DraftStore.setText(DraftStore.chatAi(widget.sessionId), text ?? '');
  }

  void _scrollToBottom({bool animate = true}) {
    void go() {
      if (!_scrollController.hasClients) return;
      final target = _scrollController.position.maxScrollExtent;
      if (animate && !context.reduceMotion) {
        _scrollController.animateTo(target, duration: const Duration(milliseconds: 260), curve: Curves.easeOutCubic);
      } else {
        _scrollController.jumpTo(target);
      }
    }

    WidgetsBinding.instance.addPostFrameCallback((_) {
      go();
      Future.delayed(const Duration(milliseconds: 120), go);
    });
  }

  void _setComposer(String text) {
    _textController.text = text;
    _textController.selection = TextSelection.collapsed(offset: text.length);
  }

  /// A saved or suggested reply goes into the box, ready to edit with the keyboard up.
  void _useReply(String text) {
    _setComposer(text);
    _textFocus.requestFocus();
  }

  Future<void> _sendMessage() async {
    final text = _textController.text.trim();
    if (text.isEmpty && _pictures.isEmpty) return;
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final chat = Provider.of<ChatProvider>(context, listen: false);
    HapticFeedback.lightImpact();
    setState(() => _cannedQuery = '');
    _setSuggestion(null);
    _textController.clear(); // an empty box removes the draft; a failed send puts the text back below
    final pictures = _pictures.take();
    _scrollToBottom();

    final ok = await chat.sendMessage(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      text: text,
      staffName: auth.adminUser?.name ?? 'You',
      images: pictures,
    );
    if (ok) {
      _scrollToBottom();
    } else if (mounted) {
      _setComposer(text);
      _pictures.add(pictures);
      showSdSnack(context, chat.errorMessage ?? 'Not sent. Check the connection; your reply is still in the box.', error: true);
    }
  }

  Future<void> _toggleTakeover() async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final chat = Provider.of<ChatProvider>(context, listen: false);
    final wasTaken = chat.isTakenOver;
    HapticFeedback.mediumImpact();
    final ok = await chat.toggleTakeover(baseUrl: auth.baseUrl!, token: auth.token!);
    if (!mounted) return;
    if (ok) {
      showSdSnack(context, wasTaken ? 'The AI is answering this chat again.' : 'You have the chat. The AI is paused.');
    } else {
      showSdSnack(context, chat.errorMessage ?? 'That did not go through. Try again.', error: true);
    }
  }

  /// Bans or suspends the visitor (their browser, IP and client account), or lifts it. A ban closes the chat.
  Future<void> _banVisitor() async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final chat = Provider.of<ChatProvider>(context, listen: false);
    final hours = await showSdSheet<int>(context, builder: (context) {
      return SafeArea(
        top: false,
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Padding(padding: const EdgeInsets.fromLTRB(24, 0, 24, 4), child: Text('Ban this visitor', style: context.tt.titleLarge)),
          Padding(
            padding: const EdgeInsets.fromLTRB(24, 0, 24, 8),
            child: Text('They can no longer chat from this browser, IP address or client account. The chat closes.',
                style: context.tt.bodySmall?.copyWith(color: context.sd.mute)),
          ),
          for (final (h, label) in const [(1, 'Suspend for 1 hour'), (24, 'Suspend for 1 day'), (168, 'Suspend for 7 days')])
            ListTile(key: Key('ban-$h'), leading: const Icon(Icons.timer_outlined), title: Text(label), onTap: () => Navigator.of(context).pop(h)),
          ListTile(key: const Key('ban-0'), leading: const Icon(Icons.block_rounded), title: const Text('Ban for good'), onTap: () => Navigator.of(context).pop(0)),
          ListTile(key: const Key('ban-lift'), leading: const Icon(Icons.lock_open_rounded), title: const Text('Lift a ban'), onTap: () => Navigator.of(context).pop(-1)),
        ]),
      );
    });
    if (hours == null || !mounted) return;
    if (hours == 0 &&
        !await showSdConfirm(context, title: 'Ban for good?', message: 'You can lift the ban later from this chat.', confirmLabel: 'Ban', destructive: true)) {
      return;
    }
    HapticFeedback.mediumImpact();
    final done = await chat.banVisitor(baseUrl: auth.baseUrl!, token: auth.token!, hours: hours < 0 ? null : hours);
    if (!mounted) return;
    showSdSnack(context, done ?? chat.errorMessage ?? 'That did not go through. Try again.', error: done == null);
  }

  Future<void> _requestAiSuggestion() async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final chat = Provider.of<ChatProvider>(context, listen: false);
    final suggestion = await chat.generateAiSuggestion(baseUrl: auth.baseUrl!, token: auth.token!);
    final ok = suggestion != null && suggestion.trim().isNotEmpty;
    // Kept even when staff left the chat while the AI was writing it.
    if (ok) DraftStore.setText(DraftStore.chatAi(widget.sessionId), suggestion.trim());
    if (!mounted) return;
    if (ok) {
      _setSuggestion(suggestion.trim());
    } else {
      showSdSnack(context, chat.errorMessage ?? 'The AI could not suggest a reply right now.', error: true);
    }
  }

  Future<void> _showCannedResponses() async {
    final chat = Provider.of<ChatProvider>(context, listen: false);
    String? picked;
    await showSdSheet(context, builder: (_) => CannedResponsesSheet(responses: chat.cannedResponses, onSelect: (text) => picked = text));
    if (picked != null && mounted) _useReply(picked!);
  }

  void _showClientProfile() {
    showSdSheet(
      context,
      expand: true,
      builder: (_) => Consumer<ChatProvider>(builder: (_, chat, __) => ClientDetailsSheet(profile: chat.clientProfile)),
    );
  }

  Future<void> _edit(ChatMessage msg) async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final chat = Provider.of<ChatProvider>(context, listen: false);
    final result = await showSdSheet<(String, bool)>(context, builder: (_) => _EditMessageForm(initial: msg.text));
    if (result == null || !mounted) return;
    final ok = await chat.editMessage(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      messageId: msg.id,
      newText: result.$1,
      notifyClient: result.$2,
    );
    if (!ok && mounted) showSdSnack(context, chat.errorMessage ?? 'Could not edit the message.', error: true);
  }

  Future<void> _delete(ChatMessage msg) async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final chat = Provider.of<ChatProvider>(context, listen: false);
    final notify = await showSdSheet<bool>(context, builder: (_) => const _DeleteMessageForm());
    if (notify == null || !mounted) return;
    final ok = await chat.deleteMessage(baseUrl: auth.baseUrl!, token: auth.token!, messageId: msg.id, notifyClient: notify);
    if (!ok && mounted) showSdSnack(context, chat.errorMessage ?? 'Could not delete the message.', error: true);
  }

  @override
  Widget build(BuildContext context) {
    final chat = Provider.of<ChatProvider>(context);
    final c = context.sd;

    final count = chat.messages.length;
    if (count > 0 && (count != _lastMessageCount || !_hasInitialScrolled)) {
      _lastMessageCount = count;
      final animate = _hasInitialScrolled;
      _hasInitialScrolled = true;
      _scrollToBottom(animate: animate);
    }

    final profile = chat.clientProfile;
    final subtitle = profile?.client.email.isNotEmpty == true ? profile!.client.email : 'Live chat';

    return Scaffold(
      appBar: AppBar(
        toolbarHeight: 64,
        titleSpacing: 0,
        shape: Border(bottom: BorderSide(color: c.line)),
        title: Row(children: [
          SdAvatar(widget.clientName, email: profile?.client.email, size: 36),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(widget.clientName, maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.titleSmall!.copyWith(fontSize: 16)),
              Text(subtitle, maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context)),
            ]),
          ),
        ]),
        actions: [
          IconButton(key: const Key('chat-ban'), tooltip: 'Ban or suspend visitor', icon: const Icon(Icons.block_rounded), onPressed: _banVisitor),
          Padding(
            padding: const EdgeInsets.only(right: 12),
            child: OutlinedButton.icon(
              onPressed: _showClientProfile,
              icon: const Icon(Icons.person_outline_rounded, size: 18),
              label: const Text('Client'),
              style: OutlinedButton.styleFrom(
                minimumSize: const Size(48, 38),
                padding: const EdgeInsets.symmetric(horizontal: 12),
                textStyle: context.tt.labelMedium,
              ),
            ),
          ),
        ],
      ),
      body: Column(children: [
        _StateStrip(taken: chat.isTakenOver, onToggle: _toggleTakeover),
        Expanded(
          child: chat.isLoadingMessages && chat.messages.isEmpty
              ? const SdLoadingList()
              : chat.messages.isEmpty
                  ? (chat.historyError != null
                      ? SdMessage(
                          icon: Icons.cloud_off_rounded,
                          error: true,
                          title: 'The conversation did not load',
                          message: chat.historyError,
                          actionLabel: 'Try again',
                          onAction: () {
                            final auth = context.read<AuthProvider>();
                            if (auth.baseUrl != null && auth.token != null) {
                              chat.fetchMessages(baseUrl: auth.baseUrl!, token: auth.token!, isInitial: true);
                            }
                          },
                        )
                      : const SdMessage(icon: Icons.forum_outlined, title: 'No messages yet'))
                  : ListView.builder(
                      controller: _scrollController,
                      physics: const AlwaysScrollableScrollPhysics(),
                      padding: const EdgeInsets.symmetric(vertical: 12),
                      itemCount: chat.messages.length,
                      itemBuilder: (_, i) {
                        final msg = chat.messages[i];
                        return SdEnter(
                            child: MessageBubble(
                          message: msg,
                          onEdit: () => _edit(msg),
                          onDelete: () => _delete(msg),
                          loadPicture: (id) {
                            final auth = context.read<AuthProvider>();
                            if (auth.baseUrl == null || auth.token == null) return Future.value(null);
                            return chat.picture(baseUrl: auth.baseUrl!, token: auth.token!, id: id);
                          },
                        ));
                      },
                    ),
        ),
        SneakPeekBar(isTyping: chat.isClientTyping, text: chat.typingPreview, name: widget.clientName),
        _composer(chat),
      ]),
    );
  }

  Widget _composer(ChatProvider chat) {
    final c = context.sd;
    final matches = _cannedQuery.isEmpty
        ? const []
        : chat.cannedResponses.where((r) {
            final sc = (r['shortcut'] ?? '').toString().toLowerCase();
            final title = (r['title'] ?? '').toString().toLowerCase();
            return sc.startsWith(_cannedQuery) || (_cannedQuery.length > 1 && title.contains(_cannedQuery.substring(1)));
          }).take(5).toList();
    final canSend = (_textController.text.trim().isNotEmpty || !_pictures.isEmpty) && !chat.isSending;
    const slim = BoxConstraints.tightFor(width: 40, height: 48); // three buttons leave the box its width

    return Material(
      color: c.surface,
      child: Container(
        decoration: BoxDecoration(border: Border(top: BorderSide(color: c.line))),
        child: SafeArea(
          top: false,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            SdReveal(
              child: matches.isEmpty
                  ? null
                  : Padding(
                padding: const EdgeInsets.fromLTRB(12, 12, 12, 0),
                child: SdPanel(children: [
                  for (final r in matches)
                    SdRow(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                      onTap: () => setState(() {
                        _useReply((r['content'] ?? r['text'] ?? '').toString());
                        _cannedQuery = '';
                      }),
                      child: Row(children: [
                        Text('${r['shortcut'] ?? ''}', style: SdText.mono(context, color: c.rust, weight: FontWeight.w500)),
                        const SizedBox(width: 10),
                        Expanded(child: Text('${r['title'] ?? ''}', maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.bodyMedium)),
                      ]),
                    ),
                ]),
              ),
            ),
            SdReveal(
              child: _suggestion == null
                  ? null
                  : Padding(
                padding: const EdgeInsets.fromLTRB(12, 12, 12, 0),
                child: SdInk(
                  radius: 14,
                  padding: const EdgeInsets.fromLTRB(14, 10, 6, 12),
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Row(children: [
                      Container(width: 6, height: 6, decoration: BoxDecoration(color: c.brand, shape: BoxShape.circle)),
                      const SizedBox(width: 8),
                      Expanded(child: Text('Suggested reply', style: context.tt.labelMedium!.copyWith(color: c.creamMute))),
                      IconButton(
                        tooltip: 'Dismiss suggestion',
                        color: c.creamMute,
                        visualDensity: VisualDensity.compact,
                        icon: const Icon(Icons.close_rounded, size: 18),
                        onPressed: () => _setSuggestion(null),
                      ),
                    ]),
                    Padding(
                      padding: const EdgeInsets.only(right: 8),
                      child: ConstrainedBox(
                        constraints: const BoxConstraints(maxHeight: 150),
                        child: SingleChildScrollView(
                          child: Text(_suggestion!, style: context.tt.bodyMedium!.copyWith(color: c.cream)),
                        ),
                      ),
                    ),
                    const SizedBox(height: 10),
                    FilledButton(
                      onPressed: () {
                        _useReply(_suggestion!);
                        _setSuggestion(null);
                      },
                      style: FilledButton.styleFrom(minimumSize: const Size(48, 38), textStyle: context.tt.labelMedium),
                      child: const Text('Use this reply'),
                    ),
                  ]),
                ),
              ),
            ),
            PictureTray(draft: _pictures),
            // The key keeps this row, and so the open keyboard, when a list or a suggestion appears above it.
            Padding(
              key: const ValueKey('composer-row'),
              padding: const EdgeInsets.fromLTRB(8, 10, 10, 10),
              child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
                IconButton(
                  tooltip: 'Suggest a reply with AI',
                  constraints: slim,
                  padding: EdgeInsets.zero,
                  onPressed: chat.isGeneratingAi ? null : _requestAiSuggestion,
                  icon: chat.isGeneratingAi
                      ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2))
                      : SdMark(size: 24, color: c.fg),
                ),
                IconButton(
                  tooltip: 'Saved replies',
                  constraints: slim,
                  padding: EdgeInsets.zero,
                  onPressed: _showCannedResponses,
                  icon: Text('/', style: SdText.mono(context, size: 20, color: c.mute, weight: FontWeight.w500)),
                ),
                if (chat.canSendImages)
                  IconButton(
                    key: const Key('chat-add-picture'),
                    tooltip: 'Add a picture',
                    constraints: slim,
                    padding: EdgeInsets.zero,
                    onPressed: _pictures.full ? null : () => addPictures(context, _pictures),
                    icon: Icon(Icons.add_photo_alternate_outlined, color: c.mute),
                  ),
                const SizedBox(width: 4),
                Expanded(
                  child: TextField(
                    key: const Key('chat-input'),
                    controller: _textController,
                    focusNode: _textFocus,
                    minLines: 1,
                    maxLines: 5,
                    textCapitalization: TextCapitalization.sentences,
                    style: context.tt.bodyLarge,
                    decoration: InputDecoration(
                      hintText: chat.isTakenOver ? 'Message ${widget.clientName.split(' ').first}' : 'Reply as staff',
                      fillColor: c.paper,
                      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                      border: OutlineInputBorder(borderRadius: BorderRadius.circular(22), borderSide: BorderSide(color: c.line2)),
                      enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(22), borderSide: BorderSide(color: c.line2)),
                      focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(22), borderSide: BorderSide(color: c.brand, width: 1.6)),
                    ),
                  ),
                ),
                const SizedBox(width: 8),
                AnimatedContainer(
                  duration: const Duration(milliseconds: 180),
                  width: 48,
                  height: 48,
                  decoration: BoxDecoration(color: canSend ? c.btn : c.line, shape: BoxShape.circle),
                  child: IconButton(
                    tooltip: 'Send',
                    onPressed: canSend ? _sendMessage : null,
                    icon: chat.isSending
                        ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                        : Icon(Icons.send_rounded, size: 20, color: canSend ? Colors.white : c.mute),
                  ),
                ),
              ]),
            ),
          ]),
        ),
      ),
    );
  }
}

class _StateStrip extends StatelessWidget {
  final bool taken;
  final VoidCallback onToggle;
  const _StateStrip({required this.taken, required this.onToggle});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Container(
      padding: const EdgeInsets.fromLTRB(16, 6, 8, 6),
      decoration: BoxDecoration(color: c.sand, border: Border(bottom: BorderSide(color: c.line))),
      child: Row(children: [
        SdPill(taken ? 'With you · AI paused' : 'AI is answering', tone: taken ? SdTone.ok : SdTone.brand, large: true),
        const Spacer(),
        taken
            ? TextButton(onPressed: onToggle, style: TextButton.styleFrom(foregroundColor: c.fg), child: const Text('Back to AI'))
            : FilledButton(
                onPressed: onToggle,
                style: FilledButton.styleFrom(minimumSize: const Size(48, 38), padding: const EdgeInsets.symmetric(horizontal: 14), textStyle: context.tt.labelMedium),
                child: const Text('Take over'),
              ),
      ]),
    );
  }
}

class _EditMessageForm extends StatefulWidget {
  final String initial;
  const _EditMessageForm({required this.initial});

  @override
  State<_EditMessageForm> createState() => _EditMessageFormState();
}

class _EditMessageFormState extends State<_EditMessageForm> {
  late final _controller = TextEditingController(text: widget.initial);
  bool _notify = false;

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Edit message', style: context.tt.titleLarge),
          const SizedBox(height: 16),
          TextField(controller: _controller, minLines: 3, maxLines: 6, autofocus: true, textCapitalization: TextCapitalization.sentences),
          const SizedBox(height: 8),
          CheckboxListTile(
            value: _notify,
            onChanged: (v) => setState(() => _notify = v ?? false),
            contentPadding: EdgeInsets.zero,
            controlAffinity: ListTileControlAffinity.leading,
            title: const Text('Show "edited" to the visitor'),
          ),
          const SizedBox(height: 8),
          FilledButton(
            onPressed: () {
              final text = _controller.text.trim();
              if (text.isEmpty) return;
              Navigator.pop(context, (text, _notify));
            },
            child: const Text('Save'),
          ),
        ]),
      ),
    );
  }
}

class _DeleteMessageForm extends StatefulWidget {
  const _DeleteMessageForm();

  @override
  State<_DeleteMessageForm> createState() => _DeleteMessageFormState();
}

class _DeleteMessageFormState extends State<_DeleteMessageForm> {
  bool _notify = false;

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Delete this message?', style: context.tt.titleLarge),
          const SizedBox(height: 8),
          Text('It disappears from the visitor’s chat window.', style: context.tt.bodyMedium!.copyWith(color: c.mute)),
          CheckboxListTile(
            value: _notify,
            onChanged: (v) => setState(() => _notify = v ?? false),
            contentPadding: EdgeInsets.zero,
            controlAffinity: ListTileControlAffinity.leading,
            title: const Text('Show "message deleted" instead'),
          ),
          const SizedBox(height: 8),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: c.bad, foregroundColor: c.onBad),
            onPressed: () => Navigator.pop(context, _notify),
            child: const Text('Delete'),
          ),
        ]),
      ),
    );
  }
}
