import 'dart:async';

import 'package:material_ui/material_ui.dart';

import '../billing/invoice_payment_screen.dart';
import '../domains/domain_detail_screen.dart';
import '../feature_registry.dart';
import '../orders/order_detail_screen.dart';
import '../services/service_actions_screen.dart';
import '../shared/ops_ui.dart';
import 'search_api.dart';

/// One box for clients, tickets, invoices, domains, services and orders.
class SearchScreen extends StatefulWidget {
  const SearchScreen({super.key});

  @override
  State<SearchScreen> createState() => _SearchScreenState();
}

class _SearchScreenState extends State<SearchScreen> {
  static const _groups = {
    'clients': ('Clients', Icons.person_outline),
    'tickets': ('Tickets', Icons.support_agent),
    'invoices': ('Invoices', Icons.receipt_outlined),
    'domains': ('Domains', Icons.language),
    'services': ('Services', Icons.dns_outlined),
    'orders': ('Orders', Icons.shopping_bag_outlined),
  };

  final _query = TextEditingController();
  Timer? _debounce;
  Map<String, dynamic>? _data;
  String? _error;
  bool _loading = false;
  int _seq = 0;

  @override
  void dispose() {
    _debounce?.cancel();
    _query.dispose();
    super.dispose();
  }

  void _changed(String text) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 400), _run);
  }

  Future<void> _run() async {
    final q = _query.text.trim();
    if (q.length < 2) {
      setState(() {
        _data = null;
        _error = null;
      });
      return;
    }
    final seq = ++_seq;
    setState(() => _loading = true);
    final res = await SearchApi.find(context, q);
    if (!mounted || seq != _seq) return;
    setState(() {
      _loading = false;
      _error = res.success ? null : (res.message ?? 'Search failed.');
      _data = res.success ? res.data : null;
    });
  }

  void _open(String group, Map<String, dynamic> item) {
    final id = item['id'] as int;
    final screen = switch (group) {
      'orders' => OrderDetailScreen(orderId: id),
      'domains' => DomainDetailScreen(domainId: id),
      'invoices' => InvoicePaymentScreen(invoiceId: id),
      'services' => ServiceActionsScreen(serviceId: id),
      _ => null,
    };
    if (screen != null) {
      Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));
    } else {
      openCoreRecord(context, group, id);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: TextField(
          key: const Key('ops-search'),
          controller: _query,
          autofocus: true,
          textInputAction: TextInputAction.search,
          decoration: const InputDecoration(hintText: 'Client, ticket, invoice, domain, order…', border: InputBorder.none),
          onChanged: _changed,
          onSubmitted: (_) {
            _debounce?.cancel();
            _run();
          },
        ),
      ),
      body: Column(children: [
        if (_loading) const LinearProgressIndicator(),
        Expanded(child: _results()),
      ]),
    );
  }

  Widget _results() {
    if (_error != null) return OpsMessage(_error!, icon: Icons.error_outline, onRetry: _run);
    final data = _data;
    if (data == null) return const OpsMessage('Type at least 2 characters.', icon: Icons.search);
    final results = (data['results'] as Map?)?.cast<String, dynamic>() ?? const {};
    final hidden = ((data['hidden'] as List?) ?? const []).cast<String>();
    final tt = Theme.of(context).textTheme;
    final children = <Widget>[];
    for (final entry in _groups.entries) {
      final items = ((results[entry.key] as List?) ?? const []).cast<Map<String, dynamic>>();
      if (items.isEmpty) continue;
      final (label, icon) = entry.value;
      children.add(Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
        child: Text(label, style: tt.titleSmall),
      ));
      for (final item in items) {
        final monoTitle = entry.key != 'clients' && entry.key != 'tickets' && entry.key != 'services';
        children.add(ListTile(
          leading: Icon(icon),
          title: Text('${item['title']}', style: monoTitle ? mono(context) : null),
          subtitle: Text('${item['subtitle']}'),
          trailing: '${item['status']}'.isEmpty ? null : StatusPill('${item['status']}'),
          onTap: () => _open(entry.key, item),
        ));
      }
    }
    if (children.isEmpty) children.add(const OpsMessage('No matches.'));
    if (hidden.isNotEmpty) {
      children.add(Padding(
        padding: const EdgeInsets.all(16),
        child: Text('Not searched (your WHMCS role): ${hidden.map((h) => _groups[h]?.$1 ?? h).join(', ')}', style: tt.bodySmall),
      ));
    }
    return ListView(children: children);
  }
}
