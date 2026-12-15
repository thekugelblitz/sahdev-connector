import 'package:material_ui/material_ui.dart';
import '../../config/theme_config.dart';
import '../../services/notification_router.dart';
import '../../ui/sd_ui.dart';
import 'cloud_chat.dart';
import 'cloud_chat_api.dart';
import 'cloud_chat_state.dart';
import 'cloud_chat_thread_screen.dart';

/// Sahdev Chat home: the workspace's chats by tab, with counts and unread marks, refreshed every
/// 5 seconds while open (push brings the rest).
class CloudChatListScreen extends StatefulWidget {
  final CloudChatPairing pairing;
  @visibleForTesting
  final CloudChatApi? api;
  const CloudChatListScreen({super.key, required this.pairing, this.api});

  @override
  State<CloudChatListScreen> createState() => _CloudChatListScreenState();
}

class _CloudChatListScreenState extends State<CloudChatListScreen> with WidgetsBindingObserver {
  late final CloudChatApi _api = widget.api ?? widget.pairing.api();
  late final CloudChatListState _state = CloudChatListState(_api)..addListener(_changed);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    NotificationRouter.isChatReady = true;
    _state.refresh();
    _state.startPolling();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) NotificationRouter.checkAndRoutePending(context);
    });
  }

  @override
  void dispose() {
    NotificationRouter.isChatReady = false;
    WidgetsBinding.instance.removeObserver(this);
    _state.dispose();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState s) {
    if (s == AppLifecycleState.resumed) {
      _state.refresh();
      _state.startPolling();
    } else if (s == AppLifecycleState.paused) {
      _state.stopPolling();
    }
  }

  bool _leaving = false;

  void _changed() {
    if (!mounted || _leaving) return;
    if (_state.signedOut) {
      _leaving = true;
      CloudChat.signedOut(context);
      return;
    }
    setState(() {});
  }

  Future<void> _signOut() async {
    final ok = await showSdConfirm(
      context,
      title: 'Sign out of Sahdev Chat?',
      message: 'This phone stops getting chats from ${widget.pairing.workspaceName}. You can pair it again from Sahdev Chat › Staff app.',
      confirmLabel: 'Sign out',
      destructive: true,
    );
    if (!ok || !mounted) return;
    _state.stopPolling();
    await CloudChat.signOut();
    if (mounted) await CloudChat.openWhmcs(context);
  }

  Future<void> _open(CloudChatSummary chat) async {
    await Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => CloudChatThreadScreen(pairing: widget.pairing, chatId: chat.id, api: widget.api),
    ));
    _state.refresh();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final canPop = Navigator.of(context).canPop();
    return Scaffold(
      appBar: AppBar(
        toolbarHeight: 64,
        title: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          const Text('Sahdev Chat'),
          Text(widget.pairing.workspaceName, style: SdText.mono(context, color: c.mute)),
        ]),
        actions: [
          IconButton(
            tooltip: 'Refresh',
            icon: const Icon(Icons.refresh_rounded),
            onPressed: _state.refresh,
          ),
          PopupMenuButton<String>(
            key: const Key('cloud-chat-menu'),
            onSelected: (v) => switch (v) {
              'whmcs' => CloudChat.openWhmcs(context),
              'signout' => _signOut(),
              _ => null,
            },
            itemBuilder: (_) => [
              if (!canPop) const PopupMenuItem(value: 'whmcs', child: Text('Switch to WHMCS')),
              const PopupMenuItem(value: 'signout', child: Text('Sign out of Sahdev Chat')),
            ],
          ),
        ],
      ),
      body: Column(children: [
        SdFilterBar([
          for (final f in CloudChatListState.filters)
            SdFilter(
              f == 'all' ? 'All' : CloudChat.statusLabel(f),
              count: _state.loaded || _state.counts.isNotEmpty ? _state.count(f) : null,
              selected: _state.filter == f,
              onTap: () => _state.setFilter(f),
            ),
        ]),
        if (_state.error != null && _state.loaded)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
            child: Text(_state.error!, style: context.tt.bodySmall?.copyWith(color: c.bad)),
          ),
        Expanded(
          child: RefreshIndicator(
            onRefresh: _state.refresh,
            child: _body(c),
          ),
        ),
      ]),
    );
  }

  Widget _body(SdColors c) {
    if (!_state.loaded) {
      if (_state.error != null) {
        return ListView(children: [
          SdMessage(icon: Icons.cloud_off_rounded, title: 'Chats did not load', message: _state.error, error: true, actionLabel: 'Try again', onAction: _state.refresh),
        ]);
      }
      return const SdLoadingList();
    }
    if (_state.chats.isEmpty) {
      return ListView(children: [
        SdMessage(
          icon: Icons.forum_outlined,
          title: _state.filter == 'waiting' ? 'Nobody is waiting' : 'No chats here',
          message: _state.filter == 'waiting' ? 'When the AI hands a visitor to a person, the chat shows here and this phone is alerted.' : null,
        ),
      ]);
    }
    return ListView.separated(
      padding: const EdgeInsets.only(bottom: 24),
      itemCount: _state.chats.length,
      separatorBuilder: (_, __) => Divider(height: 1, color: c.line),
      itemBuilder: (_, i) => _ChatRow(
        chat: _state.chats[i],
        mine: _state.chats[i].assignedUserId != null && _state.chats[i].assignedUserId == widget.pairing.userId,
        onTap: () => _open(_state.chats[i]),
      ),
    );
  }
}

SdTone cloudChatTone(String status) => switch (status) {
      'waiting' => SdTone.warn,
      'staff' => SdTone.ok,
      'ai' => SdTone.brand,
      _ => SdTone.neutral,
    };

class _ChatRow extends StatelessWidget {
  final CloudChatSummary chat;
  final bool mine;
  final VoidCallback onTap;
  const _ChatRow({required this.chat, required this.mine, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final name = CloudChat.visitor(chat.name);
    return SdRow(
      onTap: onTap,
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        SdAvatar(name, size: 40),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              if (chat.unread) ...[
                Container(
                  key: Key('unread-${chat.id}'),
                  width: 8,
                  height: 8,
                  decoration: BoxDecoration(color: c.brand, shape: BoxShape.circle),
                ),
                const SizedBox(width: 6),
              ],
              Expanded(
                child: Text(
                  name,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: context.tt.titleSmall?.copyWith(fontWeight: chat.unread ? FontWeight.w700 : FontWeight.w500),
                ),
              ),
              Text(CloudChat.when(chat.at), style: SdText.mono(context, color: c.mute)),
            ]),
            const SizedBox(height: 2),
            Text(
              chat.last,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: context.tt.bodyMedium?.copyWith(color: chat.unread ? c.fg : c.soft),
            ),
            const SizedBox(height: 6),
            Wrap(spacing: 6, runSpacing: 4, children: [
              SdPill(CloudChat.statusLabel(chat.status), tone: cloudChatTone(chat.status)),
              if (mine) const SdPill('Yours', tone: SdTone.ok, dot: false),
              if (chat.bubble.isNotEmpty) SdPill(chat.bubble, dot: false),
            ]),
          ]),
        ),
      ]),
    );
  }
}
