import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:intl/intl.dart';
import 'package:provider/provider.dart';
import '../providers/auth_provider.dart';
import '../services/api_service.dart';
import '../ui/account_sheet.dart';
import '../ui/sd_ui.dart';
import '../widgets/invoice_detail_modal.dart';

const _invoiceFilters = [('Unpaid', 'Unpaid'), ('Overdue', 'Overdue'), ('Paid', 'Paid'), ('Cancelled', 'Cancelled'), ('all', 'All')];

class InvoicesScreen extends StatefulWidget {
  final String? initialFilter;
  final String? initialSearch;

  const InvoicesScreen({super.key, this.initialFilter, this.initialSearch});

  @override
  State<InvoicesScreen> createState() => _InvoicesScreenState();
}

class _InvoicesScreenState extends State<InvoicesScreen> {
  final ApiService _api = ApiService();
  final _searchController = TextEditingController();
  List<Map<String, dynamic>> _invoices = [];
  bool _isLoading = false;
  String? _errorMessage;
  late String _statusFilter;
  int _total = 0;
  String _sort = 'newest';
  static const _sorts = [('newest', 'Newest first'), ('due_soonest', 'Due date, soonest'), ('due_latest', 'Due date, latest'), ('total_high', 'Total, highest')];

  bool get _pushed => widget.initialSearch != null || widget.initialFilter != null;

  @override
  void initState() {
    super.initState();
    _statusFilter = widget.initialFilter ?? (widget.initialSearch != null ? 'all' : 'Unpaid');
    if (widget.initialSearch?.isNotEmpty == true) _searchController.text = widget.initialSearch!;
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadInvoices());
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  Future<void> _loadInvoices() async {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() {
      _isLoading = true;
      _errorMessage = null;
    });
    try {
      final res = await _api.getInvoices(baseUrl: auth.baseUrl!, token: auth.token!, search: _searchController.text.trim(), status: _statusFilter, page: 1, sort: _sort);
      if (!mounted) return;
      setState(() {
        if (res.success && res.data != null) {
          _invoices = (res.data!['invoices'] as List<dynamic>? ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
          _total = (res.data!['total'] as num?)?.toInt() ?? _invoices.length;
        } else {
          _errorMessage = res.message ?? 'Invoices did not load.';
        }
      });
    } catch (_) {
      if (mounted) setState(() => _errorMessage = 'No connection. Check the network and try again.');
    } finally {
      if (mounted) setState(() => _isLoading = false);
    }
  }

  void _open(int id) {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null || id <= 0) return;
    InvoiceDetailModal.show(context, invoiceId: id, baseUrl: auth.baseUrl!, token: auth.token!, onInvoiceUpdated: _loadInvoices);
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
    final c = context.sd;
    // Owed per currency: clients pay in different currencies, so the amounts are never added across them.
    final owedBy = <String, double>{};
    final look = <String, (String, String)>{}; // code -> WHMCS prefix and suffix, read off an invoice total
    final fmt = NumberFormat('#,##0.00');
    var overdue = 0;
    for (final inv in _invoices) {
      final st = '${inv['status'] ?? ''}'.toLowerCase();
      if (st == 'unpaid' || st == 'overdue') {
        final code = '${inv['currency_code'] ?? ''}';
        final amount = double.tryParse('${inv['total'] ?? 0}'.replaceAll(',', '')) ?? 0;
        owedBy[code] = (owedBy[code] ?? 0) + amount;
        final shown = '${inv['total_display'] ?? ''}';
        final at = shown.indexOf(fmt.format(amount));
        if (at >= 0) look[code] = (shown.substring(0, at), shown.substring(at + fmt.format(amount).length));
      }
      if (st == 'overdue' || inv['is_overdue'] == true) overdue++;
    }
    String inCurrency(String code, double v) {
      final l = look[code];
      if (l != null) return '${l.$1}${fmt.format(v)}${l.$2}';
      return code.isEmpty ? fmt.format(v) : '${fmt.format(v)} $code';
    }

    final owed = owedBy.isEmpty ? fmt.format(0) : owedBy.entries.map((e) => inCurrency(e.key, e.value)).join(' + ');
    final query = _searchController.text.trim();
    final showStrip = _invoices.isNotEmpty && (_statusFilter == 'Unpaid' || _statusFilter == 'Overdue' || _statusFilter == 'all');

    return SdTabPage(
      appBar: _pushed
          ? AppBar(toolbarHeight: 64, title: const Text('Invoices'))
          : sdHomeAppBar(context, title: 'Invoices', actions: [
              SdSortButton(
                title: 'Sort invoices',
                options: _sorts,
                current: _sort,
                onChanged: (s) {
                  setState(() => _sort = s);
                  _loadInvoices();
                },
              ),
              const SdSearchAllButton(),
              const SdAccountButton(),
            ]),
      header: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
          child: SdSearchField(controller: _searchController, hint: 'Invoice number, client or amount', onSubmitted: (_) => _loadInvoices()),
        ),
        SdFilterBar([
          for (final f in _invoiceFilters)
            SdFilter(f.$2, selected: _statusFilter.toLowerCase() == f.$1.toLowerCase(), onTap: () {
              HapticFeedback.selectionClick();
              setState(() => _statusFilter = f.$1);
              _loadInvoices();
            }),
        ], padding: const EdgeInsets.fromLTRB(16, 8, 16, 12)),
      ],
      body: (context) => RefreshIndicator(
            edgeOffset: MediaQuery.paddingOf(context).top,
            onRefresh: _loadInvoices,
            child: _isLoading && _invoices.isEmpty
                ? const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList())
                : _errorMessage != null && _invoices.isEmpty
                    ? _fill(SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'Invoices did not load', message: _errorMessage, actionLabel: 'Try again', onAction: _loadInvoices))
                    : _invoices.isEmpty
                        ? _fill(SdMessage(
                            icon: Icons.receipt_long_outlined,
                            title: query.isNotEmpty ? 'No invoice matches "$query"' : (_statusFilter == 'Unpaid' ? 'Nothing unpaid' : 'No invoices here'),
                            message: query.isEmpty && _statusFilter == 'Unpaid' ? 'Every invoice in this view is paid.' : null,
                          ))
                        : ListView(
                            physics: const AlwaysScrollableScrollPhysics(),
                            keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
                            padding: EdgeInsets.fromLTRB(16, MediaQuery.paddingOf(context).top, 16, 24 + MediaQuery.paddingOf(context).bottom),
                            children: [
                              if (showStrip) ...[
                                SdStatStrip([
                                  SdStat(owed, 'Owed in this list'),
                                  SdStat('$overdue', 'Overdue', valueColor: overdue > 0 ? c.bad : null),
                                  SdStat('$_total', _total == 1 ? 'Invoice' : 'Invoices'),
                                ]),
                                const SizedBox(height: 16),
                              ],
                              SdPanel(children: [
                                for (final inv in _invoices) _InvoiceRow(invoice: inv, onTap: () => _open(int.tryParse('${inv['id']}') ?? 0)),
                              ]),
                              if (_total > _invoices.length)
                                Padding(
                                  padding: const EdgeInsets.only(top: 12),
                                  child: Text('Showing ${_invoices.length} of $_total. Search to narrow it down.', textAlign: TextAlign.center, style: context.tt.bodySmall),
                                ),
                            ],
                          ),
          ),
    );
  }
}

class _InvoiceRow extends StatelessWidget {
  final Map<String, dynamic> invoice;
  final VoidCallback onTap;
  const _InvoiceRow({required this.invoice, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final i = invoice;
    final id = '${i['id'] ?? ''}';
    final number = (i['invoice_num']?.toString().isNotEmpty == true) ? i['invoice_num'].toString() : id;
    final status = i['status']?.toString() ?? 'Unpaid';
    final due = i['due_date']?.toString() ?? '';
    final paidOrDue = status.toLowerCase() == 'paid' ? 'issued ${i['date'] ?? ''}' : 'due $due';
    final late = status.toLowerCase() == 'overdue' || i['is_overdue'] == true;

    return SdRow(
      onTap: onTap,
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Text('#$number', style: SdText.mono(context, size: 13, color: c.fg, weight: FontWeight.w500)),
              const SizedBox(width: 8),
              Flexible(child: Text(i['client_name']?.toString() ?? 'Client', maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.bodyMedium!.copyWith(fontWeight: FontWeight.w600))),
            ]),
            const SizedBox(height: 4),
            Text(paidOrDue, style: SdText.mono(context, color: late ? c.bad : c.mute)),
          ]),
        ),
        const SizedBox(width: 12),
        Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
          Text('${i['total_display'] ?? i['total'] ?? '0.00'}', style: context.tt.titleSmall!.copyWith(fontFeatures: SdText.tabular)),
          const SizedBox(height: 4),
          SdPill(late && status.toLowerCase() == 'unpaid' ? 'Overdue' : status, tone: late ? SdTone.bad : sdToneForStatus(status)),
        ]),
      ]),
    );
  }
}
