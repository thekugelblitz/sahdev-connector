import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../models/chat_session.dart';
import '../providers/auth_provider.dart';
import '../providers/queue_provider.dart';
import '../services/background_service.dart';
import '../ui/account_sheet.dart';
import '../ui/sd_ui.dart';
import '../widgets/session_card.dart';
import 'chat_screen.dart';

/// Chats: the live queue. The counter strip doubles as the filter; a dark banner
/// calls out anyone who asked for a person.
class QueueScreen extends StatefulWidget {
  const QueueScreen({super.key});

  @override
  State<QueueScreen> createState() => _QueueScreenState();
}

class _QueueScreenState extends State<QueueScreen> {
  final _searchController = TextEditingController();
  bool _searching = false;
  QueueProvider? _polled;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final auth = Provider.of<AuthProvider>(context, listen: false);
      if (auth.baseUrl != null && auth.token != null) {
        _polled = Provider.of<QueueProvider>(context, listen: false)..startPolling(baseUrl: auth.baseUrl!, token: auth.token!);
      }
    });
  }

  @override
  void dispose() {
    // After a sign-out the old token must not keep polling from the pairing screen.
    _polled?.stopPolling();
    _searchController.dispose();
    super.dispose();
  }

  void _setFilter(String key) {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final queue = Provider.of<QueueProvider>(context, listen: false);
    if (auth.baseUrl == null || auth.token == null) return;
    queue.setFilter(queue.activeFilter == key ? 'all' : key, baseUrl: auth.baseUrl!, token: auth.token!);
  }

  void _openChat(ChatSession s) {
    final queue = Provider.of<QueueProvider>(context, listen: false);
    queue.acknowledgeAlert();
    BackgroundService().silenceCurrentAlert(s.id);
    Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => ChatScreen(
        sessionId: s.id,
        sessionUuid: s.uuid,
        clientName: s.client.name,
        initialTakenOver: s.isTakenOver,
        clientId: s.client.id,
      ),
    ));
  }

  @override
  Widget build(BuildContext context) {
    final auth = Provider.of<AuthProvider>(context);
    final queue = Provider.of<QueueProvider>(context);
    final c = context.sd;
    final f = queue.activeFilter;
    final closed = f == 'closed';
    final sessions = queue.sessions;
    final waiting = queue.countFor('summoned') ?? 0;

    String n(String key) {
      final v = queue.countFor(key);
      return v == null ? '–' : '$v';
    }

    final titles = {
      'all': 'Live now',
      'summoned': 'Waiting for a person',
      'active': 'AI is answering',
      'taken_over': 'With staff',
      'my_chats': 'Your chats',
      'closed': 'Closed chats',
    };

    return SdTabPage(
      appBar: sdHomeAppBar(
        context,
        title: closed ? 'Closed chats' : 'Chats',
        leading: closed
            ? IconButton(
                tooltip: 'Back to live chats',
                icon: const Icon(Icons.arrow_back_rounded),
                onPressed: () => _setFilter('all'),
              )
            : null,
        actions: [
          IconButton(
            tooltip: _searching ? 'Close search' : 'Search chats',
            icon: Icon(_searching ? Icons.close_rounded : Icons.search_rounded),
            onPressed: () => setState(() {
              _searching = !_searching;
              if (!_searching) {
                _searchController.clear();
                queue.setSearchQuery('');
              }
            }),
          ),
          if (!closed)
            IconButton(
              tooltip: 'Closed chats',
              icon: const Icon(Icons.history_rounded),
              onPressed: () => _setFilter('closed'),
            ),
          const SdAccountButton(),
        ],
      ),
      header: [
        if (_searching)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
            child: SdSearchField(
              controller: _searchController,
              hint: 'Name, email or domain',
              autofocus: true,
              onChanged: queue.setSearchQuery,
            ),
          ),
      ],
      body: (context) => RefreshIndicator(
        edgeOffset: MediaQuery.paddingOf(context).top,
        onRefresh: () async {
          if (auth.baseUrl != null && auth.token != null) {
            await queue.fetchQueue(baseUrl: auth.baseUrl!, token: auth.token!);
          }
        },
        child: CustomScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          slivers: [
            SliverPadding(
              padding: EdgeInsets.fromLTRB(16, 4 + MediaQuery.paddingOf(context).top, 16, 0),
              sliver: SliverList.list(children: [
                if (!closed)
                  SdStatStrip([
                    SdStat(n('summoned'), 'Waiting',
                        valueColor: waiting > 0 ? c.bad : null, selected: f == 'summoned', onTap: () => _setFilter('summoned')),
                    SdStat(n('active'), 'With AI', selected: f == 'active', onTap: () => _setFilter('active')),
                    SdStat(n('taken_over'), 'With staff', selected: f == 'taken_over', onTap: () => _setFilter('taken_over')),
                    SdStat(n('my_chats'), 'Yours', selected: f == 'my_chats', onTap: () => _setFilter('my_chats')),
                  ]),
                if (!closed && waiting > 0 && (f == 'all' || f == 'summoned')) ...[
                  const SizedBox(height: 12),
                  _SummonBanner(
                    queue: queue,
                    onOpen: () {
                      final first = queue.sessions.where((s) => s.isUrgentSummon).toList();
                      if (first.isNotEmpty) {
                        _openChat(first.first);
                      } else {
                        _setFilter('summoned');
                      }
                    },
                  ),
                ],
                const SizedBox(height: 16),
              ]),
            ),
            if (queue.isLoading && sessions.isEmpty)
              const SliverToBoxAdapter(child: SdLoadingList(rows: 5))
            else if (sessions.isEmpty)
              SliverFillRemaining(
                hasScrollBody: false,
                child: queue.searchQuery.isNotEmpty
                    ? SdMessage(
                        icon: Icons.search_off_rounded,
                        title: 'No chat matches "${queue.searchQuery}"',
                        message: 'Search covers names, emails and domains.',
                        actionLabel: 'Clear search',
                        onAction: () {
                          _searchController.clear();
                          queue.setSearchQuery('');
                        },
                      )
                    : SdMessage(
                        icon: closed ? Icons.history_rounded : Icons.forum_outlined,
                        title: closed
                            ? 'No closed chats yet'
                            : f == 'all'
                                ? 'No one is chatting right now'
                                : 'Nothing in ${titles[f]!.toLowerCase()}',
                        message: closed ? null : 'New website chats appear here as they start. The AI answers first.',
                      ),
              )
            else
              SliverPadding(
                padding: EdgeInsets.fromLTRB(16, 0, 16, 24 + MediaQuery.paddingOf(context).bottom),
                sliver: SliverToBoxAdapter(
                  child: SdPanel(
                    title: titles[f],
                    meta: '${sessions.length} ${sessions.length == 1 ? 'chat' : 'chats'}',
                    children: [for (final s in sessions) SessionCard(session: s, onTap: () => _openChat(s))],
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class _SummonBanner extends StatelessWidget {
  final QueueProvider queue;
  final VoidCallback onOpen;
  const _SummonBanner({required this.queue, required this.onOpen});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final urgent = queue.sessions.where((s) => s.isUrgentSummon).toList();
    final count = queue.urgentSummonsCount;
    final first = urgent.isNotEmpty ? urgent.first : null;
    final title = count == 1 && first != null
        ? '${first.client.name.split(' ').first} asked for a person'
        : '$count people asked for a person';
    final sub = first != null ? '${first.lastMessage?.timeAgo ?? sdAgo(first.lastMessageAt)} · ${first.source.domain}' : 'Open the chat to stop the ringing';

    return Semantics(
      liveRegion: true,
      child: SdInk(
        padding: const EdgeInsets.fromLTRB(16, 12, 12, 12),
        radius: 14,
        child: Row(children: [
          _PulseDot(color: const Color(0xFFFF7A6B), still: context.reduceMotion),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: context.tt.titleSmall!.copyWith(color: c.cream)),
              const SizedBox(height: 2),
              Text(sub, maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context, color: c.creamMute)),
            ]),
          ),
          IconButton(
            tooltip: 'Silence alert',
            color: c.creamMute,
            icon: const Icon(Icons.volume_off_outlined, size: 20),
            onPressed: () {
              BackgroundService().silenceCurrentAlert();
              queue.acknowledgeAlert();
              showSdSnack(context, 'Alert silenced. The chat stays in Waiting.');
            },
          ),
          FilledButton(
            onPressed: onOpen,
            style: FilledButton.styleFrom(minimumSize: const Size(64, 40), padding: const EdgeInsets.symmetric(horizontal: 14)),
            child: const Text('Join'),
          ),
        ]),
      ),
    );
  }
}

class _PulseDot extends StatefulWidget {
  final Color color;
  final bool still;
  const _PulseDot({required this.color, required this.still});

  @override
  State<_PulseDot> createState() => _PulseDotState();
}

class _PulseDotState extends State<_PulseDot> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 1600));

  @override
  void initState() {
    super.initState();
    if (!widget.still) _c.repeat();
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return SizedBox.square(
      dimension: 22,
      child: AnimatedBuilder(
        animation: _c,
        builder: (_, __) => Stack(alignment: Alignment.center, children: [
          Container(
            width: 10 + 12 * _c.value,
            height: 10 + 12 * _c.value,
            decoration: BoxDecoration(shape: BoxShape.circle, color: widget.color.withAlpha((90 * (1 - _c.value)).round())),
          ),
          Container(width: 10, height: 10, decoration: BoxDecoration(shape: BoxShape.circle, color: widget.color)),
        ]),
      ),
    );
  }
}
