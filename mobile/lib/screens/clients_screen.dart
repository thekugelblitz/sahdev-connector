import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';
import '../services/draft_store.dart';
import '../features/clients/client_edit_screen.dart';
import '../providers/auth_provider.dart';
import '../services/api_service.dart';
import '../ui/account_sheet.dart';
import '../ui/sd_ui.dart';
import '../widgets/create_ticket_modal.dart';
import '../widgets/invoice_detail_modal.dart';
import '../widgets/service_detail_modal.dart';
import 'invoices_screen.dart';
import 'ticket_detail_screen.dart';

const _clientFilters = [('all', 'All'), ('Active', 'Active'), ('Inactive', 'Inactive'), ('Closed', 'Closed')];

class ClientsScreen extends StatefulWidget {
  const ClientsScreen({super.key});

  @override
  State<ClientsScreen> createState() => _ClientsScreenState();
}

class _ClientsScreenState extends State<ClientsScreen> {
  final ApiService _api = ApiService();
  final _searchController = TextEditingController();
  List<Map<String, dynamic>> _clients = [];
  bool _isLoading = false;
  String? _errorMessage;
  String _statusFilter = 'all';
  String _sort = 'newest';
  static const _sorts = [('newest', 'Newest first'), ('oldest', 'Oldest first'), ('name', 'Name, A to Z'), ('company', 'Company, A to Z')];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadClients());
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  Future<void> _loadClients() async {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });
    try {
      final res =
          await _api.getClients(baseUrl: auth.baseUrl!, token: auth.token!, search: _searchController.text.trim(), status: _statusFilter, sort: _sort);
      if (!mounted) return;
      setState(() {
        if (res.success && res.data != null) {
          _clients = (res.data!['clients'] as List<dynamic>? ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
        } else {
          _errorMessage = res.message ?? 'Clients did not load.';
        }
      });
    } catch (_) {
      if (mounted) setState(() => _errorMessage = 'No connection. Check the network and try again.');
    } finally {
      if (mounted) setState(() => _isLoading = false);
    }
  }

  void _open(Map<String, dynamic> client) {
    final auth = context.read<AuthProvider>();
    final id = int.tryParse('${client['id']}') ?? 0;
    if (auth.baseUrl == null || auth.token == null || id <= 0) return;
    ClientProfileModal.show(context,
        clientId: id, baseUrl: auth.baseUrl!, token: auth.token!, initialSummary: client, onClientUpdated: _loadClients);
  }

  @override
  Widget build(BuildContext context) {
    final query = _searchController.text.trim();
    return SdTabPage(
      appBar: sdHomeAppBar(context, title: 'Clients', actions: [
        SdSortButton(
          title: 'Sort clients',
          options: _sorts,
          current: _sort,
          onChanged: (s) {
            setState(() => _sort = s);
            _loadClients();
          },
        ),
        const SdSearchAllButton(),
        const SdAccountButton(),
      ]),
      header: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
          child: SdSearchField(controller: _searchController, hint: 'Name, company, email or domain', onSubmitted: (_) => _loadClients()),
        ),
        SdFilterBar([
          for (final f in _clientFilters)
            SdFilter(f.$2, selected: _statusFilter == f.$1, onTap: () {
              setState(() => _statusFilter = f.$1);
              _loadClients();
            }),
        ], padding: const EdgeInsets.fromLTRB(16, 8, 16, 12)),
      ],
      body: (context) => RefreshIndicator(
            edgeOffset: MediaQuery.paddingOf(context).top,
            onRefresh: _loadClients,
            child: _isLoading && _clients.isEmpty
                ? const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList())
                : _errorMessage != null && _clients.isEmpty
                    ? _fill(SdMessage(
                        icon: Icons.cloud_off_rounded,
                        error: true,
                        title: 'Clients did not load',
                        message: _errorMessage,
                        actionLabel: 'Try again',
                        onAction: _loadClients))
                    : _clients.isEmpty
                        ? _fill(SdMessage(
                            icon: Icons.person_search_outlined,
                            title: query.isEmpty ? 'No clients here' : 'No client matches "$query"',
                            message: query.isEmpty ? null : 'Try an email address, a company name or a domain.',
                          ))
                        : ListView(
                            physics: const AlwaysScrollableScrollPhysics(),
                            keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
                            padding: EdgeInsets.fromLTRB(16, MediaQuery.paddingOf(context).top, 16, 24 + MediaQuery.paddingOf(context).bottom),
                            children: [
                              SdPanel(children: [for (final c in _clients) _ClientRow(client: c, onTap: () => _open(c))])
                            ],
                          ),
          ),
    );
  }

  Widget _fill(Widget child) => LayoutBuilder(
        builder: (context, box) => SingleChildScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          // Centred in the room below the glass top, so a shrinking screen (keyboard) never slides it under.
          padding: EdgeInsets.only(top: MediaQuery.paddingOf(context).top),
          child: ConstrainedBox(
            constraints: BoxConstraints(minHeight: (box.maxHeight - MediaQuery.paddingOf(context).top).clamp(0, double.infinity)),
            child: child,
          ),
        ),
      );
}

class _ClientRow extends StatelessWidget {
  final Map<String, dynamic> client;
  final VoidCallback onTap;
  const _ClientRow({required this.client, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final name = client['name']?.toString() ?? 'Client';
    final company = client['company']?.toString() ?? '';
    final email = client['email']?.toString() ?? '';
    final status = client['status']?.toString() ?? 'Active';
    final services = int.tryParse('${client['active_services'] ?? 0}') ?? 0;
    final unpaid = int.tryParse('${client['unpaid_invoices'] ?? 0}') ?? 0;
    final tickets = int.tryParse('${client['open_tickets'] ?? 0}') ?? 0;
    final sub = [if (company.isNotEmpty && company != 'Individual') company, if (email.isNotEmpty) email].join(' · ');

    return SdRow(
      onTap: onTap,
      child: Row(children: [
        SdAvatar(name, email: email),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Flexible(child: Text(name, maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.titleSmall)),
              if (status.toLowerCase() != 'active') ...[
                const SizedBox(width: 8),
                SdPill(status, dot: false),
              ],
            ]),
            if (sub.isNotEmpty) Text(sub, maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.bodySmall),
            const SizedBox(height: 4),
            Text(
              [
                '$services ${services == 1 ? 'service' : 'services'}',
                if (tickets > 0) '$tickets open ${tickets == 1 ? 'ticket' : 'tickets'}',
              ].join(' · '),
              style: context.tt.bodySmall,
            ),
          ]),
        ),
        if (unpaid > 0) SdPill('$unpaid unpaid', tone: SdTone.bad, dot: false) else Icon(Icons.chevron_right_rounded, color: c.mute),
      ]),
    );
  }
}

/// A client's full WHMCS profile: contact, money, services, tickets, invoices, staff notes.
class ClientProfileModal extends StatefulWidget {
  final int clientId;
  final String baseUrl;
  final String token;
  final Map<String, dynamic> initialSummary;
  final VoidCallback? onClientUpdated;

  const ClientProfileModal({
    super.key,
    required this.clientId,
    required this.baseUrl,
    required this.token,
    required this.initialSummary,
    this.onClientUpdated,
  });

  static void show(
    BuildContext context, {
    required int clientId,
    required String baseUrl,
    required String token,
    Map<String, dynamic>? initialSummary,
    VoidCallback? onClientUpdated,
  }) {
    showSdSheet(
      context,
      expand: true,
      builder: (_) => ClientProfileModal(
        clientId: clientId,
        baseUrl: baseUrl,
        token: token,
        initialSummary: initialSummary ?? {'id': clientId},
        onClientUpdated: onClientUpdated,
      ),
    );
  }

  @override
  State<ClientProfileModal> createState() => _ClientProfileModalState();
}

class _ClientProfileModalState extends State<ClientProfileModal> {
  final ApiService _api = ApiService();
  bool _isLoading = true;
  bool _failed = false;
  Map<String, dynamic>? _profile;

  @override
  void initState() {
    super.initState();
    _loadProfile();
  }

  Future<void> _loadProfile() async {
    setState(() {
      _isLoading = true;
      _failed = false;
    });
    try {
      final res = await _api.getClientProfile(baseUrl: widget.baseUrl, token: widget.token, clientId: widget.clientId);
      if (!mounted) return;
      setState(() {
        _isLoading = false;
        if (res.success && res.data != null) {
          _profile = res.data!;
        } else {
          _failed = true;
        }
      });
    } catch (_) {
      if (mounted) {
        setState(() {
          _isLoading = false;
          _failed = true;
        });
      }
    }
  }

  Future<void> _launch(String url) async {
    try {
      final uri = Uri.parse(url);
      if (await canLaunchUrl(uri)) {
        await launchUrl(uri, mode: LaunchMode.externalApplication);
      } else if (mounted) {
        showSdSnack(context, 'No app on this phone can open that.');
      }
    } catch (_) {}
  }

  Future<void> _addNote() async {
    final text = await showSdSheet<String>(context, builder: (_) => _NoteForm(clientId: widget.clientId));
    if (text == null || text.trim().isEmpty || !mounted) return;
    final res = await _api.addClientNote(baseUrl: widget.baseUrl, token: widget.token, clientId: widget.clientId, note: text.trim());
    if (!mounted) return;
    if (res.success) {
      DraftStore.setText(_NoteForm.draftKey(widget.clientId), ''); // kept until WHMCS has it
      showSdSnack(context, 'Note saved. Only staff can see it.');
      _loadProfile();
    } else {
      showSdSnack(context, res.message ?? 'The note did not save. Try again.', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final client = Map<String, dynamic>.from((_profile?['client'] ?? widget.initialSummary) as Map);
    final services = (_profile?['services'] as List<dynamic>?) ?? [];
    final tickets = (_profile?['tickets'] as List<dynamic>?) ?? [];
    final invoices = (_profile?['invoices'] as List<dynamic>?) ?? [];
    final notes = (_profile?['notes'] as List<dynamic>?) ?? [];

    final name = client['name']?.toString() ?? 'Client';
    final email = client['email']?.toString() ?? '';
    final phone = client['phone']?.toString() ?? '';
    final company = client['company']?.toString() ?? '';
    final address = client['address']?.toString() ?? '';
    final credit = (client['credit_display'] ?? client['credit'])?.toString() ?? '0.00';
    final unpaidTotal = (client['unpaid_total_display'] ?? client['unpaid_total'])?.toString() ?? '0.00';
    final status = client['status']?.toString() ?? 'Active';
    final hasPhone = phone.isNotEmpty && phone != '—';
    final hasEmail = email.isNotEmpty && email != 'Not provided';
    final owes = (double.tryParse('${client['unpaid_total'] ?? 0}'.replaceAll(',', '')) ?? 0) > 0;

    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: EdgeInsets.fromLTRB(16, 0, 16, 28 + MediaQuery.paddingOf(context).bottom),
      children: [
        Row(children: [
          SdAvatar(name, email: email, size: 56),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(name, style: context.tt.headlineSmall),
              Text(
                [if (company.isNotEmpty && company != 'Individual') company, 'client ${widget.clientId}'].join(' · '),
                style: context.tt.bodySmall,
              ),
            ]),
          ),
          SdPill(status, tone: sdToneForStatus(status)),
          IconButton(
            tooltip: 'Edit profile',
            icon: const Icon(Icons.edit_outlined),
            onPressed: () async {
              final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => ClientEditScreen(clientId: widget.clientId)));
              if (saved == true && mounted) {
                _loadProfile();
                widget.onClientUpdated?.call();
              }
            },
          ),
        ]),
        const SizedBox(height: 16),
        // Narrow padding so three actions fit on one line on small phones.
        OutlinedButtonTheme(
          data: OutlinedButtonThemeData(
              style: Theme.of(context)
                  .outlinedButtonTheme
                  .style!
                  .copyWith(padding: const WidgetStatePropertyAll(EdgeInsets.symmetric(horizontal: 10)))),
          child: Row(children: [
            if (hasPhone) ...[
              Expanded(
                  child: OutlinedButton.icon(
                      onPressed: () => _launch('tel:$phone'), icon: const Icon(Icons.call_outlined, size: 18), label: const Text('Call'))),
              const SizedBox(width: 8),
            ],
            if (hasEmail) ...[
              Expanded(
                  child: OutlinedButton.icon(
                      onPressed: () => _launch('mailto:$email'),
                      icon: const Icon(Icons.mail_outline_rounded, size: 18),
                      label: const Text('Email'))),
              const SizedBox(width: 8),
            ],
            Expanded(
              child: FilledButton(
                onPressed: () => CreateTicketModal.show(context,
                    initialClientId: widget.clientId, initialClientName: name, onTicketCreated: _loadProfile),
                style: FilledButton.styleFrom(padding: const EdgeInsets.symmetric(horizontal: 10)),
                child: const Text('New ticket', maxLines: 1, softWrap: false),
              ),
            ),
          ]),
        ),
        const SizedBox(height: 16),
        SdStatStrip([
          SdStat(unpaidTotal, 'Unpaid', valueColor: owes ? c.bad : null),
          SdStat(credit, 'Credit'),
          SdStat('${tickets.length}', 'Tickets'),
        ]),
        if (_isLoading && _profile == null)
          const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator()))
        else if (_failed && _profile == null)
          SdMessage(
              icon: Icons.cloud_off_rounded,
              error: true,
              title: 'The profile did not load',
              actionLabel: 'Try again',
              onAction: _loadProfile)
        else ...[
          const SdSectionTitle('Contact'),
          SdPanel(children: [
            SdKV('Email', email, mono: true),
            SdKV('Phone', hasPhone ? phone : '', mono: true),
            if (address.isNotEmpty) SdKV('Address', address),
          ]),
          SdSectionTitle('Services', trailing: Text('${services.length}', style: SdText.mono(context))),
          if (services.isEmpty)
            Text('No services.', style: context.tt.bodySmall)
          else
            SdPanel(children: [
              for (final s in services)
                Builder(builder: (context) {
                  final m = Map<String, dynamic>.from(s as Map);
                  final st = m['domainstatus']?.toString() ?? 'Active';
                  return SdRow(
                    onTap: () => ServiceDetailModal.show(
                      context,
                      {...m, 'client_name': name, 'client_email': email},
                      baseUrl: widget.baseUrl,
                      token: widget.token,
                      onServiceUpdated: _loadProfile,
                    ),
                    child: Row(children: [
                      Expanded(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Text(m['domain']?.toString() ?? '—', style: SdText.mono(context, size: 13, color: c.fg, weight: FontWeight.w500)),
                          Text(m['product_name']?.toString() ?? 'Service', style: context.tt.bodySmall),
                        ]),
                      ),
                      SdPill(st, tone: sdToneForStatus(st)),
                    ]),
                  );
                }),
            ]),
          SdSectionTitle(
            'Tickets',
            trailing: TextButton(
              onPressed: () =>
                  CreateTicketModal.show(context, initialClientId: widget.clientId, initialClientName: name, onTicketCreated: _loadProfile),
              child: const Text('New'),
            ),
          ),
          if (tickets.isEmpty)
            Text('No tickets from this client.', style: context.tt.bodySmall)
          else
            SdPanel(children: [
              for (final t in tickets)
                Builder(builder: (context) {
                  final m = Map<String, dynamic>.from(t as Map);
                  final id = int.tryParse('${m['id']}');
                  final st = m['status']?.toString() ?? 'Open';
                  return SdRow(
                    onTap: id == null
                        ? null
                        : () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => TicketDetailScreen(ticketId: id))),
                    child: Row(children: [
                      Expanded(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Text('#${m['tid'] ?? id}', style: SdText.mono(context)),
                          Text(m['title']?.toString() ?? 'Ticket',
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                              style: context.tt.bodyLarge!.copyWith(fontWeight: FontWeight.w500)),
                        ]),
                      ),
                      const SizedBox(width: 8),
                      SdPill(st, tone: sdToneForStatus(st)),
                    ]),
                  );
                }),
            ]),
          SdSectionTitle(
            'Invoices',
            trailing: TextButton(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => InvoicesScreen(initialSearch: name))),
              child: const Text('See all'),
            ),
          ),
          if (invoices.isEmpty)
            Text('No invoices.', style: context.tt.bodySmall)
          else
            SdPanel(children: [
              for (final inv in invoices)
                Builder(builder: (context) {
                  final m = Map<String, dynamic>.from(inv as Map);
                  final st = m['status']?.toString() ?? 'Unpaid';
                  final id = int.tryParse('${m['id']}');
                  return SdRow(
                    onTap: id == null
                        ? null
                        : () => InvoiceDetailModal.show(context,
                            invoiceId: id, baseUrl: widget.baseUrl, token: widget.token, onInvoiceUpdated: _loadProfile),
                    child: Row(children: [
                      Expanded(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Text('#${m['invoicenum']?.toString().isNotEmpty == true ? m['invoicenum'] : m['id']}',
                              style: SdText.mono(context, size: 13, color: c.fg, weight: FontWeight.w500)),
                          Text('due ${m['duedate'] ?? '—'}', style: SdText.mono(context)),
                        ]),
                      ),
                      Text('${m['total_display'] ?? m['total'] ?? '0.00'}', style: context.tt.titleSmall!.copyWith(fontFeatures: SdText.tabular)),
                      const SizedBox(width: 10),
                      SdPill(st, tone: sdToneForStatus(st)),
                    ]),
                  );
                }),
            ]),
          SdSectionTitle('Staff notes', trailing: TextButton(onPressed: _addNote, child: const Text('Add note'))),
          if (notes.isEmpty)
            Text('No notes yet. Notes are visible to staff only.', style: context.tt.bodySmall)
          else
            SdPanel(children: [
              for (final n in notes)
                Builder(builder: (context) {
                  final m = Map<String, dynamic>.from(n as Map);
                  return Padding(
                    padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      SelectableText(m['note']?.toString() ?? '', style: context.tt.bodyMedium),
                      const SizedBox(height: 4),
                      Text(
                        [m['admin_name'] ?? m['admin'] ?? 'Staff', m['date'] ?? m['created'] ?? '']
                            .where((v) => '$v'.isNotEmpty)
                            .join(' · '),
                        style: SdText.mono(context),
                      ),
                    ]),
                  );
                }),
            ]),
        ],
      ],
    );
  }
}

class _NoteForm extends StatefulWidget {
  final int clientId;
  const _NoteForm({required this.clientId});

  static String draftKey(int clientId) => 'client_note_$clientId';

  @override
  State<_NoteForm> createState() => _NoteFormState();
}

class _NoteFormState extends State<_NoteForm> {
  final _controller = TextEditingController();
  late final DraftBinding _draft = DraftStore.bind(_controller, _NoteForm.draftKey(widget.clientId));

  @override
  void initState() {
    super.initState();
    _draft;
  }

  @override
  void dispose() {
    _draft.dispose();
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
          Text('Staff note', style: context.tt.titleLarge),
          const SizedBox(height: 4),
          Text('Saved to the client in WHMCS. Clients never see notes.', style: context.tt.bodySmall),
          const SizedBox(height: 16),
          TextField(controller: _controller, minLines: 3, maxLines: 8, autofocus: true, textCapitalization: TextCapitalization.sentences),
          const SizedBox(height: 16),
          FilledButton(
            onPressed: () {
              HapticFeedback.lightImpact();
              Navigator.pop(context, _controller.text);
            },
            child: const Text('Save note'),
          ),
        ]),
      ),
    );
  }
}
