import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../features/offline/offline_widgets.dart';
import '../providers/auth_provider.dart';
import '../providers/ticket_provider.dart';
import '../services/status_colors.dart';
import '../ui/account_sheet.dart';
import '../ui/sd_ui.dart';
import '../widgets/create_ticket_modal.dart';
import 'ticket_detail_screen.dart';

/// Used only with an older connector that does not send WHMCS's own list (`filters`).
const _fallbackFilters = [
  ('Awaiting reply', 'awaiting_reply'),
  ('Customer reply', 'customer_reply'),
  ('Open', 'open'),
  ('In progress', 'in_progress'),
  ('On hold', 'on_hold'),
  ('Answered', 'answered'),
  ('Closed', 'closed'),
  ('All', 'all'),
];

class TicketsScreen extends StatefulWidget {
  const TicketsScreen({super.key});

  @override
  State<TicketsScreen> createState() => _TicketsScreenState();
}

class _TicketsScreenState extends State<TicketsScreen> {
  final _searchController = TextEditingController();
  final _scrollController = ScrollController();
  bool _searching = false;

  @override
  void initState() {
    super.initState();
    _scrollController.addListener(_onScroll);
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadTickets(refresh: true));
  }

  @override
  void dispose() {
    _scrollController.removeListener(_onScroll);
    _scrollController.dispose();
    _searchController.dispose();
    super.dispose();
  }

  void _onScroll() {
    if (!_scrollController.hasClients) return;
    if (_scrollController.position.pixels >= _scrollController.position.maxScrollExtent - 250) {
      final auth = context.read<AuthProvider>();
      if (auth.baseUrl != null && auth.token != null) {
        context.read<TicketProvider>().loadMoreTickets(baseUrl: auth.baseUrl!, token: auth.token!);
      }
    }
  }

  Future<void> _loadTickets({bool refresh = false}) async {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl != null && auth.token != null) {
      await context.read<TicketProvider>().fetchTickets(baseUrl: auth.baseUrl!, token: auth.token!, refresh: refresh);
    }
  }

  void _search(String q) {
    final auth = context.read<AuthProvider>();
    if (_scrollController.hasClients) _scrollController.jumpTo(0);
    if (auth.baseUrl != null && auth.token != null) {
      context.read<TicketProvider>().setSearchQuery(q.trim(), baseUrl: auth.baseUrl!, token: auth.token!);
    }
  }

  String _norm(String s) => s.toLowerCase().replaceAll(RegExp(r'[ -]'), '_');

  static const _sorts = [
    ('lastreply_asc', 'Oldest last reply first', 'As WHMCS lists them'),
    ('lastreply_desc', 'Newest last reply first', null),
    ('date_desc', 'Newest opened first', null),
    ('date_asc', 'Oldest opened first', null),
    ('priority', 'Priority, high first', null),
  ];

  void _chooseSort(TicketProvider tp) {
    final auth = context.read<AuthProvider>();
    showSdSheet(context, builder: (ctx) {
      final c = ctx.sd;
      return SafeArea(
        top: false,
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Padding(padding: const EdgeInsets.fromLTRB(20, 0, 20, 8), child: Text('Sort tickets', style: ctx.tt.titleMedium)),
          for (final (key, title, note) in _sorts)
            ListTile(
              title: Text(title),
              subtitle: note == null ? null : Text(note),
              trailing: tp.sort == key ? Icon(Icons.check_rounded, color: c.rust) : null,
              onTap: () {
                Navigator.of(ctx).pop();
                if (_scrollController.hasClients) _scrollController.jumpTo(0);
                if (auth.baseUrl != null && auth.token != null) tp.setSort(key, baseUrl: auth.baseUrl!, token: auth.token!);
              },
            ),
          const SizedBox(height: 8),
        ]),
      );
    });
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final tp = context.watch<TicketProvider>();
    final selected = _norm(tp.statusFilter);
    // WHMCS's own views, no more and no less; the fixed list only for an older connector.
    final views = tp.filters.isNotEmpty
        ? [for (final f in tp.filters) ('${f['label']}', _norm('${f['key']}'), (f['count'] as num?)?.toInt() ?? 0)]
        : [
            for (final f in _fallbackFilters)
              (f.$1, f.$2, f.$2 == 'all' ? (tp.counts['total'] ?? tp.totalTickets) : (tp.counts[f.$2] ?? 0)),
          ];
    final label = views.firstWhere((f) => f.$2 == selected, orElse: () => ('Tickets', '', 0)).$1;

    return SdTabPage(
      appBar: sdHomeAppBar(context, title: 'Tickets', actions: [
        IconButton(
          key: const Key('new-ticket'),
          tooltip: 'New ticket',
          icon: const Icon(Icons.add_rounded),
          onPressed: () => CreateTicketModal.show(context, onTicketCreated: () => _loadTickets(refresh: true)),
        ),
        IconButton(
          tooltip: 'Sort tickets',
          icon: const Icon(Icons.sort_rounded),
          onPressed: () => _chooseSort(tp),
        ),
        IconButton(
          tooltip: _searching ? 'Close search' : 'Search tickets',
          icon: Icon(_searching ? Icons.close_rounded : Icons.search_rounded),
          onPressed: () {
            setState(() => _searching = !_searching);
            if (!_searching && tp.searchQuery.isNotEmpty) {
              _searchController.clear();
              _search('');
            }
          },
        ),
        const SdAccountButton(),
      ]),
      header: [
        if (_searching)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
            child: SdSearchField(
              controller: _searchController,
              hint: 'Ticket number, client or subject',
              autofocus: true,
              onSubmitted: _search,
            ),
          ),
        SdFilterBar([
          for (final f in views)
            SdFilter(
              f.$1,
              count: f.$3,
              selected: selected == f.$2,
              onTap: () {
                if (_scrollController.hasClients) _scrollController.jumpTo(0);
                if (auth.baseUrl != null && auth.token != null) {
                  tp.setStatusFilter(f.$2, baseUrl: auth.baseUrl!, token: auth.token!);
                }
              },
            ),
        ]),
        if (tp.offline) OfflineBanner(savedAt: tp.offlineSavedAt),
      ],
      body: (context) => _body(context, tp, label),
    );
  }

  Widget _body(BuildContext context, TicketProvider tp, String label) {
    if (tp.isLoading && tp.tickets.isEmpty) return const SingleChildScrollView(child: SdLoadingList());
    final top = MediaQuery.paddingOf(context).top;
    Widget scrollable(Widget child) => RefreshIndicator(
          edgeOffset: top,
          onRefresh: () => _loadTickets(refresh: true),
          child: LayoutBuilder(
            builder: (context, box) => SingleChildScrollView(
              physics: const AlwaysScrollableScrollPhysics(),
              // Centred in the room below the glass top, so a shrinking screen (keyboard) never slides it under.
              padding: EdgeInsets.only(top: MediaQuery.paddingOf(context).top),
              child: ConstrainedBox(
                constraints: BoxConstraints(minHeight: (box.maxHeight - MediaQuery.paddingOf(context).top).clamp(0, double.infinity)),
                child: child,
              ),
            ),
          ),
        );
    if (tp.errorMessage != null && tp.tickets.isEmpty) {
      return scrollable(SdMessage(
        icon: Icons.cloud_off_rounded,
        error: true,
        title: 'Tickets did not load',
        message: tp.errorMessage,
        actionLabel: 'Try again',
        onAction: () => _loadTickets(refresh: true),
      ));
    }
    if (tp.tickets.isEmpty && tp.notice != null) {
      return scrollable(SdMessage(icon: Icons.lock_outline_rounded, title: 'No ticket departments', message: tp.notice));
    }
    if (tp.tickets.isEmpty) {
      final awaiting = _norm(tp.statusFilter) == 'awaiting_reply';
      return scrollable(tp.searchQuery.isNotEmpty
          ? SdMessage(
              icon: Icons.search_off_rounded,
              title: 'No tickets match "${tp.searchQuery}"',
              message: 'Search covers ticket numbers, subjects and client names.',
              actionLabel: 'Clear search',
              onAction: () {
                _searchController.clear();
                _search('');
              },
            )
          : SdMessage(
              icon: Icons.inbox_outlined,
              title: awaiting ? 'All caught up' : 'No $label tickets',
              message: awaiting ? 'No client is waiting on a reply.' : null,
            ));
    }
    return RefreshIndicator(
      edgeOffset: top,
      onRefresh: () => _loadTickets(refresh: true),
      child: ListView(
        controller: _scrollController,
        physics: const AlwaysScrollableScrollPhysics(),
        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
        padding: EdgeInsets.fromLTRB(16, top, 16, 96 + MediaQuery.paddingOf(context).bottom),
        children: [
          SdPanel(children: [for (final t in tp.tickets) _TicketRow(ticket: t)]),
          if (tp.isLoadingMore)
            const Padding(
              padding: EdgeInsets.symmetric(vertical: 20),
              child: Center(child: SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2))),
            ),
        ],
      ),
    );
  }
}

class _TicketRow extends StatelessWidget {
  final Map<String, dynamic> ticket;
  const _TicketRow({required this.ticket});

  @override
  Widget build(BuildContext context) {
    final status = ticket['status']?.toString() ?? 'Open';
    final priority = ticket['priority']?.toString() ?? 'Medium';
    final tid = ticket['tid']?.toString() ?? '${ticket['id']}';
    final client = ticket['client_name']?.toString() ?? 'Client';
    final title = ticket['title']?.toString() ?? 'No subject';
    final dept = ticket['department']?.toString() ?? 'Support';
    final lastReply = ticket['last_reply']?.toString() ?? '';
    final awaiting = ticket['is_awaiting_reply'] == true;
    final high = const ['high', 'critical', 'urgent'].contains(priority.toLowerCase());
    final tone = awaiting ? SdTone.warn : sdToneForStatus(status);
    final assigned = ticket['assigned_staff']?.toString() ?? '';
    // The AI insight the WHMCS ticket list shows; null before the ticket is analysed or without Ticket AI.
    final insight = ticket['insight'] is Map ? Map<String, dynamic>.from(ticket['insight'] as Map) : null;
    final summary = '${insight?['ticket_summary'] ?? ''}'.trim();
    final c = context.sd;

    return SdRow(
      onTap: () {
        final id = ticket['id'] is int ? ticket['id'] as int : int.tryParse('${ticket['id']}') ?? 0;
        Navigator.push(context, MaterialPageRoute(builder: (_) => TicketDetailScreen(ticketId: id)));
      },
      onLongPress: insight == null ? null : () => showSdSheet(context, builder: (_) => TicketInsightSheet(tid: tid, insight: insight)),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Expanded(child: Text('#$tid · $dept', maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context))),
          if (lastReply.isNotEmpty) Text(lastReply, style: SdText.mono(context)),
        ]),
        const SizedBox(height: 6),
        Text(title, maxLines: 2, overflow: TextOverflow.ellipsis, style: context.tt.titleSmall),
        const SizedBox(height: 3),
        Text.rich(
          TextSpan(children: [
            TextSpan(text: client),
            if (assigned.isNotEmpty) TextSpan(text: '  ·  $assigned', style: TextStyle(color: c.mute)),
          ]),
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: context.tt.bodySmall,
        ),
        if (summary.isNotEmpty) ...[
          const SizedBox(height: 8),
          GestureDetector(
            behavior: HitTestBehavior.opaque,
            onTap: () => showSdSheet(context, builder: (_) => TicketInsightSheet(tid: tid, insight: insight!)),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Padding(padding: const EdgeInsets.only(top: 2), child: SdMark(size: 13, color: c.rust)),
              const SizedBox(width: 7),
              Expanded(child: Text(summary, maxLines: 2, overflow: TextOverflow.ellipsis, style: context.tt.bodySmall!.copyWith(color: c.mute))),
            ]),
          ),
        ],
        const SizedBox(height: 10),
        Wrap(spacing: 6, runSpacing: 6, children: [
          SdPill(status, tone: tone, color: StatusColors.of(status, fallback: ticket['status_color'])),
          if (high) SdPill('$priority priority', tone: SdTone.bad, dot: false),
          if (insight != null) ...insightPills(insight),
        ]),
      ]),
    );
  }
}

/// Sentiment always, urgency only when it is high: the rest is one tap away in [TicketInsightSheet].
List<Widget> insightPills(Map<String, dynamic> ins) {
  final score = (ins['sentiment_score'] as num?)?.toInt() ?? 0;
  final label = '${ins['sentiment_label'] ?? ''}'.trim();
  final urgency = '${ins['urgency'] ?? ''}'.trim();
  return [
    if (label.isNotEmpty || score > 0) SdPill([if (label.isNotEmpty) label, if (score > 0) '$score/10'].join(' '), tone: _sentimentTone(score)),
    if (const ['high', 'critical'].contains(urgency.toLowerCase())) SdPill('$urgency urgency', tone: SdTone.bad, dot: false),
  ];
}

SdTone _sentimentTone(int score) => score > 6 ? SdTone.bad : score > 3 ? SdTone.warn : SdTone.ok;

/// Everything the WHMCS ticket list shows for one ticket: summary, sentiment, urgency, tone, replies, tags.
class TicketInsightSheet extends StatelessWidget {
  final String tid;
  final Map<String, dynamic> insight;
  const TicketInsightSheet({super.key, required this.tid, required this.insight});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    String v(String k) => '${insight[k] ?? ''}'.trim();
    final score = (insight['sentiment_score'] as num?)?.toInt() ?? 0;
    final replies = (insight['admin_reply_count'] as num?)?.toInt() ?? 0;
    final tags = (insight['tags'] is List ? insight['tags'] as List : const []).map((t) => '$t').where((t) => t.isNotEmpty).toList();
    final summary = v('ticket_summary');
    return SafeArea(
      top: false,
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            SdMark(size: 18, color: c.rust),
            const SizedBox(width: 8),
            Expanded(child: Text('Sahdev insight', style: context.tt.titleMedium)),
            Text('#$tid', style: SdText.mono(context)),
          ]),
          if (summary.isNotEmpty) ...[
            const SizedBox(height: 14),
            SelectableText(summary, style: context.tt.bodyMedium!.copyWith(height: 1.5)),
          ],
          const SizedBox(height: 16),
          SdPanel(children: [
            if (v('sentiment_label').isNotEmpty || score > 0)
              SdKV('Sentiment', [if (v('sentiment_label').isNotEmpty) v('sentiment_label'), if (score > 0) '$score/10 (higher is more negative)'].join(' · ')),
            if (v('urgency').isNotEmpty) SdKV('Urgency', v('urgency')),
            if (v('client_tone').isNotEmpty) SdKV('Client tone', v('client_tone')),
            if (replies > 0) SdKV('Staff replies', '$replies${v('last_admin_name').isNotEmpty ? ' · last by ${v('last_admin_name')}' : ''}'),
            if (v('analyzed_at').isNotEmpty) SdKV('Analysed', v('analyzed_at'), mono: true),
          ]),
          if (tags.isNotEmpty) ...[
            const SizedBox(height: 14),
            Wrap(spacing: 6, runSpacing: 6, children: [for (final t in tags) SdPill(t, dot: false)]),
          ],
        ]),
      ),
    );
  }
}
