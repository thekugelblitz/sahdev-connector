import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../providers/auth_provider.dart';
import '../services/api_service.dart';
import '../ui/account_sheet.dart';
import '../ui/sd_ui.dart';
import '../widgets/service_detail_modal.dart';
import 'clients_screen.dart';

const _serviceFilters = [('all', 'All'), ('Active', 'Active'), ('Suspended', 'Suspended'), ('Pending', 'Pending'), ('Terminated', 'Terminated')];

class ServicesScreen extends StatefulWidget {
  const ServicesScreen({super.key});

  @override
  State<ServicesScreen> createState() => _ServicesScreenState();
}

class _ServicesScreenState extends State<ServicesScreen> {
  final ApiService _api = ApiService();
  final _searchController = TextEditingController();
  List<Map<String, dynamic>> _services = [];
  bool _isLoading = false;
  String? _errorMessage;
  String _statusFilter = 'all';
  String _sort = 'newest';
  static const _sorts = [('newest', 'Newest first'), ('next_due', 'Next due date, soonest'), ('domain', 'Domain, A to Z'), ('amount', 'Amount, highest')];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadServices());
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  Future<void> _loadServices() async {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });
    try {
      final res = await _api.getServices(baseUrl: auth.baseUrl!, token: auth.token!, search: _searchController.text.trim(), status: _statusFilter, sort: _sort);
      if (!mounted) return;
      setState(() {
        if (res.success && res.data != null) {
          _services = (res.data!['services'] as List<dynamic>? ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
        } else {
          _errorMessage = res.message ?? 'Services did not load.';
        }
      });
    } catch (_) {
      if (mounted) setState(() => _errorMessage = 'No connection. Check the network and try again.');
    } finally {
      if (mounted) setState(() => _isLoading = false);
    }
  }

  void _open(Map<String, dynamic> s) {
    final auth = context.read<AuthProvider>();
    final clientId = int.tryParse('${s['client_id'] ?? ''}');
    ServiceDetailModal.show(
      context,
      s,
      baseUrl: auth.baseUrl,
      token: auth.token,
      onServiceUpdated: _loadServices,
      onViewClient: clientId != null && clientId > 0 && auth.baseUrl != null && auth.token != null
          ? () => ClientProfileModal.show(
                context,
                clientId: clientId,
                baseUrl: auth.baseUrl!,
                token: auth.token!,
                initialSummary: {'id': clientId, 'name': s['client_name'] ?? 'Client', 'email': s['client_email'] ?? ''},
                onClientUpdated: _loadServices,
              )
          : null,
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

  @override
  Widget build(BuildContext context) {
    final query = _searchController.text.trim();
    return SdTabPage(
      appBar: sdHomeAppBar(context, title: 'Services', actions: [
        SdSortButton(
          title: 'Sort services',
          options: _sorts,
          current: _sort,
          onChanged: (s) {
            setState(() => _sort = s);
            _loadServices();
          },
        ),
        const SdSearchAllButton(),
        const SdAccountButton(),
      ]),
      header: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
          child: SdSearchField(controller: _searchController, hint: 'Domain, plan or client', onSubmitted: (_) => _loadServices()),
        ),
        SdFilterBar([
          for (final f in _serviceFilters)
            SdFilter(f.$2, selected: _statusFilter == f.$1, onTap: () {
              setState(() => _statusFilter = f.$1);
              _loadServices();
            }),
        ], padding: const EdgeInsets.fromLTRB(16, 8, 16, 12)),
      ],
      body: (context) => RefreshIndicator(
            edgeOffset: MediaQuery.paddingOf(context).top,
            onRefresh: _loadServices,
            child: _isLoading && _services.isEmpty
                ? const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList())
                : _errorMessage != null && _services.isEmpty
                    ? _fill(SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'Services did not load', message: _errorMessage, actionLabel: 'Try again', onAction: _loadServices))
                    : _services.isEmpty
                        ? _fill(SdMessage(
                            icon: Icons.dns_outlined,
                            title: query.isEmpty ? 'No services here' : 'No service matches "$query"',
                            message: query.isEmpty ? null : 'Search covers domains, plan names and client names.',
                          ))
                        : ListView(
                            physics: const AlwaysScrollableScrollPhysics(),
                            keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
                            padding: EdgeInsets.fromLTRB(16, MediaQuery.paddingOf(context).top, 16, 24 + MediaQuery.paddingOf(context).bottom),
                            children: [SdPanel(children: [for (final s in _services) _ServiceRow(service: s, onTap: () => _open(s))])],
                          ),
          ),
    );
  }
}

class _ServiceRow extends StatelessWidget {
  final Map<String, dynamic> service;
  final VoidCallback onTap;
  const _ServiceRow({required this.service, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final s = service;
    final domain = s['domain']?.toString() ?? '';
    final product = s['product_name']?.toString() ?? 'Hosting plan';
    final status = s['status']?.toString() ?? 'Active';
    final price = (s['price_display'] ?? s['price'])?.toString() ?? '';
    final cycle = s['billing_cycle']?.toString() ?? '';
    final due = s['next_due_date']?.toString() ?? '';

    return SdRow(
      onTap: onTap,
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(domain.isEmpty ? product : domain,
                maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context, size: 14, color: c.fg, weight: FontWeight.w500)),
            const SizedBox(height: 3),
            Text('$product · ${s['client_name'] ?? 'Client'}', maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.bodySmall),
            if (due.isNotEmpty) ...[
              const SizedBox(height: 3),
              Text('next due $due', style: SdText.mono(context)),
            ],
          ]),
        ),
        const SizedBox(width: 12),
        Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
          SdPill(status, tone: sdToneForStatus(status)),
          if (price.isNotEmpty) ...[
            const SizedBox(height: 8),
            Text(cycle.isEmpty ? price : '$price / ${cycle.toLowerCase()}', style: SdText.mono(context, color: c.fg)),
          ],
        ]),
      ]),
    );
  }
}
