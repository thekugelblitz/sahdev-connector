import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../providers/auth_provider.dart';
import '../providers/ticket_provider.dart';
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

    return Scaffold(
      appBar: sdHomeAppBar(context, title: 'Tickets', actions: [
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
      floatingActionButton: FloatingActionButton.extended(
        icon: const Icon(Icons.add_rounded),
        label: const Text('New ticket'),
        onPressed: () {
          HapticFeedback.lightImpact();
          CreateTicketModal.show(context, onTicketCreated: () => _loadTickets(refresh: true));
        },
      ),
      body: Column(children: [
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
        Expanded(child: _body(tp, label)),
      ]),
    );
  }

  Widget _body(TicketProvider tp, String label) {
    if (tp.isLoading && tp.tickets.isEmpty) return const SingleChildScrollView(child: SdLoadingList());
    Widget scrollable(Widget child) => RefreshIndicator(
          onRefresh: () => _loadTickets(refresh: true),
          child: LayoutBuilder(
            builder: (_, box) => SingleChildScrollView(
              physics: const AlwaysScrollableScrollPhysics(),
              child: ConstrainedBox(constraints: BoxConstraints(minHeight: box.maxHeight), child: child),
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
      onRefresh: () => _loadTickets(refresh: true),
      child: ListView(
        controller: _scrollController,
        physics: const AlwaysScrollableScrollPhysics(),
        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 96),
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

    return SdRow(
      onTap: () {
        final id = ticket['id'] is int ? ticket['id'] as int : int.tryParse('${ticket['id']}') ?? 0;
        Navigator.push(context, MaterialPageRoute(builder: (_) => TicketDetailScreen(ticketId: id)));
      },
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Expanded(child: Text('#$tid · $dept', maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context))),
          if (lastReply.isNotEmpty) Text(lastReply, style: SdText.mono(context)),
        ]),
        const SizedBox(height: 6),
        Text(title, maxLines: 2, overflow: TextOverflow.ellipsis, style: context.tt.titleSmall),
        const SizedBox(height: 3),
        Text(client, maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.bodySmall),
        const SizedBox(height: 10),
        Wrap(spacing: 6, runSpacing: 6, children: [
          SdPill(status, tone: tone),
          if (high) SdPill('$priority priority', tone: SdTone.bad, dot: false),
        ]),
      ]),
    );
  }
}
