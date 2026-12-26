import 'package:material_ui/material_ui.dart';

import '../../ui/record_links.dart';
import '../shared/ops_ui.dart';
import '../../ui/sd_ui.dart';
import 'orders_api.dart';

class OrderDetailScreen extends StatefulWidget {
  final int orderId;

  const OrderDetailScreen({super.key, required this.orderId});

  @override
  State<OrderDetailScreen> createState() => _OrderDetailScreenState();
}

class _OrderDetailScreenState extends State<OrderDetailScreen> {
  Map<String, dynamic>? _order;
  String? _error;
  bool _busy = false;
  bool _changed = false;

  // As on WHMCS's order page: before accepting, each new service is placed on a server and each new
  // domain with a registrar, right in the Items list. Keyed by service / domain id.
  final Map<int, int> _server = {};
  final Map<int, String> _registrar = {};

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await OrdersApi.detail(context, widget.orderId);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load the order.');
      if (res.success) {
        _order = res.data!['order'] as Map<String, dynamic>;
        _resetPicks();
      }
    });
  }

  /// The connector's accept options; null from a connector older than 6.8.3 or for a non-pending order.
  Map<String, dynamic>? get _accept => (_order?['accept'] as Map?)?.cast<String, dynamic>();

  List<Map<String, dynamic>> get _items => ((_order?['items'] as List?) ?? const []).cast<Map<String, dynamic>>();

  List<Map> get _registrars => ((_accept?['registrars'] as List?) ?? const []).cast<Map>();

  List<Map> _serversOf(Map item) => (((_accept?['servers'] as Map?)?['${item['module']}'] as List?) ?? const []).cast<Map>();

  List<Map<String, dynamic>> get _newServices =>
      _accept == null ? const [] : _items.where((i) => i['type'] == 'service' && i['status'] == 'Pending' && _serversOf(i).isNotEmpty).toList();

  List<Map<String, dynamic>> get _newDomains =>
      _accept == null ? const [] : _items.where((i) => i['type'] == 'domain' && '${i['status']}'.startsWith('Pending')).toList();

  /// Starts each pick at the item's current server (else the first one in use) and current registrar.
  void _resetPicks() {
    _server.clear();
    _registrar.clear();
    for (final s in _newServices) {
      final servers = _serversOf(s);
      final current = sdId(s['server_id']);
      _server[sdId(s['id'])] = servers.any((v) => sdId(v['id']) == current)
          ? current
          : sdId(servers.firstWhere((v) => v['disabled'] != true, orElse: () => servers.first)['id']);
    }
    for (final d in _newDomains) {
      _registrar[sdId(d['id'])] = _registrars.any((r) => r['module'] == d['registrar']) ? '${d['registrar']}' : '';
    }
  }

  String _serverName(Map item) {
    final pick = _server[sdId(item['id'])];
    return '${_serversOf(item).firstWhere((v) => sdId(v['id']) == pick, orElse: () => const {'name': '?'})['name']}';
  }

  String _registrarName(Map item) {
    final pick = _registrar[sdId(item['id'])] ?? '';
    if (pick.isEmpty) return 'no registrar';
    return '${_registrars.firstWhere((r) => r['module'] == pick, orElse: () => {'name': pick})['name']}';
  }

  Future<void> _act(String op) async {
    final o = _order!;
    final who = '${o['client_name']}';
    var sendEmail = true;
    var autosetup = true;
    var sendRegistrar = true;
    final newServices = op == 'accept' ? _newServices : const <Map<String, dynamic>>[];
    final newDomains = op == 'accept' ? _newDomains : const <Map<String, dynamic>>[];
    final picks = [
      for (final s in newServices) '${s['title']} on ${_serverName(s)}',
      for (final d in newDomains) '${d['title']} with ${_registrarName(d)}',
    ];
    final texts = <String, (String, String, String)>{
      'accept': (
        'Accept order #${o['id']}?',
        picks.isNotEmpty
            ? 'Accepts the order for $who: ${picks.join('; ')}. Change these under Items.'
            : 'Accepts the order for $who. WHMCS then runs its normal acceptance: each service and domain is '
                'set up or registered the way its product is configured.',
        'Accept order',
      ),
      'cancel': (
        'Cancel order #${o['id']}?',
        'Sets the order and its pending items to Cancelled. No payment is refunded.',
        'Cancel order',
      ),
      'fraud': (
        'Mark order #${o['id']} as fraud?',
        'Sets the order for $who and its items to Fraud.',
        'Mark as fraud',
      ),
      'pending': (
        'Set order #${o['id']} back to Pending?',
        'Moves the order back to Pending so it can be reviewed again.',
        'Set to Pending',
      ),
    };
    final (title, message, label) = texts[op]!;
    final ok = await confirmChange(
      context,
      title: title,
      message: message,
      confirmLabel: label,
      destructive: op == 'cancel' || op == 'fraud',
      extra: op == 'accept'
          ? (ctx, setState) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                if (newServices.isNotEmpty)
                  SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const Text('Run module create'),
                    subtitle: const Text('Sets up each new service on its server'),
                    value: autosetup,
                    onChanged: (v) => setState(() => autosetup = v),
                  ),
                if (newDomains.isNotEmpty)
                  SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const Text('Send to registrar'),
                    subtitle: const Text('Registers or transfers each new domain'),
                    value: sendRegistrar,
                    onChanged: (v) => setState(() => sendRegistrar = v),
                  ),
                SwitchListTile(
                  key: const Key('accept-send-email'),
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Send welcome emails'),
                  value: sendEmail,
                  onChanged: (v) => setState(() => sendEmail = v),
                ),
              ])
          : null,
    );
    if (!ok || !mounted) return;
    setState(() => _busy = true);
    final res = op == 'accept'
        ? await OrdersApi.act(
            context,
            widget.orderId,
            op,
            sendEmail: sendEmail,
            autosetup: newServices.isEmpty ? null : autosetup,
            sendRegistrar: newDomains.isEmpty ? null : sendRegistrar,
            picks: {
              for (final s in newServices) 'server_${sdId(s['id'])}': '${_server[sdId(s['id'])]}',
              for (final d in newDomains) 'registrar_${sdId(d['id'])}': _registrar[sdId(d['id'])] ?? '',
            },
          )
        : await OrdersApi.act(context, widget.orderId, op);
    if (!mounted) return;
    setState(() => _busy = false);
    if (!res.success) {
      showOpsSnack(context, res.message ?? 'WHMCS refused the change.');
      return;
    }
    _changed = true;
    showOpsSnack(context, 'Order #${o['id']}: ${res.data!['old_status']} → ${res.data!['new_status']}');
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final o = _order;
    return PopScope<bool>(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) Navigator.of(context).pop(_changed);
      },
      child: Scaffold(
        appBar: AppBar(title: Text('Order #${widget.orderId}')),
        body: o == null
            ? (_error != null
                ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load)
                : const SdLoadingList())
            : RefreshIndicator(onRefresh: _load, child: _body(o)),
      ),
    );
  }

  /// The server or registrar choice under a new item, as WHMCS's order page shows it.
  Widget? _pick(Map<String, dynamic> i) {
    final id = sdId(i['id']);
    if (_server.containsKey(id) && i['type'] == 'service') {
      return DropdownButtonFormField<int>(
        key: Key('order-server-$id'),
        initialValue: _server[id],
        isExpanded: true,
        decoration: const InputDecoration(labelText: 'Server', isDense: true),
        items: [
          for (final v in _serversOf(i))
            DropdownMenuItem(
              value: sdId(v['id']),
              child: Text(v['disabled'] == true ? '${v['name']} · disabled' : '${v['name']}', overflow: TextOverflow.ellipsis),
            ),
        ],
        onChanged: _busy ? null : (v) => setState(() => _server[id] = v!),
      );
    }
    if (_registrar.containsKey(id) && i['type'] == 'domain') {
      return DropdownButtonFormField<String>(
        key: Key('order-registrar-$id'),
        initialValue: _registrar[id],
        isExpanded: true,
        decoration: const InputDecoration(labelText: 'Registrar', isDense: true),
        items: [
          const DropdownMenuItem(value: '', child: Text('None')),
          for (final r in _registrars) DropdownMenuItem(value: '${r['module']}', child: Text('${r['name']}', overflow: TextOverflow.ellipsis)),
        ],
        onChanged: _busy ? null : (v) => setState(() => _registrar[id] = v ?? ''),
      );
    }
    return null;
  }

  Widget _body(Map<String, dynamic> o) {
    final tt = Theme.of(context).textTheme;
    final status = '${o['status']}';
    final items = _items;
    final ops = <(String, String)>[
      if (status == 'Pending') ('accept', 'Accept'),
      if (status != 'Cancelled') ('cancel', 'Cancel'),
      if (status != 'Fraud') ('fraud', 'Mark as fraud'),
      if (status != 'Pending') ('pending', 'Set to Pending'),
    ];
    return ListView(padding: const EdgeInsets.all(16), children: [
      Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(child: Text('${o['amount_display']}', style: mono(context, tt.headlineSmall))),
              StatusPill(status),
            ]),
            const SizedBox(height: 12),
            InfoRow('Client', '${o['client_name']}',
                onTap: sdId(o['client_id']) > 0 ? () => sdOpenRecord(context, SdRecord.client, sdId(o['client_id']), name: '${o['client_name']}') : null),
            InfoRow('Email', '${o['client_email']}'),
            InfoRow('Date', '${o['date']}', monospace: true),
            InfoRow('Order number', '${o['ordernum']}', monospace: true),
            InfoRow('Payment', '${o['payment_method']}'),
            InfoRow('Invoice', sdId(o['invoice_id']) > 0 ? '#${o['invoice_id']} · ${o['invoice_status']}' : '',
                monospace: true, onTap: sdId(o['invoice_id']) > 0 ? () => sdOpenRecord(context, SdRecord.invoice, sdId(o['invoice_id'])) : null),
            InfoRow('Promo code', '${o['promo_code']}', monospace: true),
            InfoRow('IP address', '${o['ip_address']}', monospace: true),
            InfoRow('Notes', '${o['notes']}'),
          ]),
        ),
      ),
      const SizedBox(height: 12),
      Text('Items', style: tt.titleMedium),
      Card(
        child: Column(children: [
          if (items.isEmpty) const ListTile(title: Text('No items on this order.')),
          for (final i in items) ...[
            ListTile(
              // A service or domain line opens it; an addon has no page of its own.
              onTap: i['type'] == 'addon' || sdId(i['id']) <= 0
                  ? null
                  : () => sdOpenRecord(context, i['type'] == 'domain' ? SdRecord.domain : SdRecord.service, sdId(i['id'])),
              leading: Icon(i['type'] == 'domain' ? Icons.language : (i['type'] == 'addon' ? Icons.extension_outlined : Icons.dns_outlined)),
              title: Text('${i['title']}'),
              subtitle: Text('${i['subtitle']}', style: mono(context, tt.bodySmall)),
              trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
                Text('${i['amount_display']}', style: mono(context, tt.bodySmall)),
                const SizedBox(height: 4),
                StatusPill('${i['status']}'),
              ]),
            ),
            if (_pick(i) case final pick?) Padding(padding: const EdgeInsets.fromLTRB(72, 0, 16, 14), child: pick),
          ],
        ]),
      ),
      // A pending order without the accept options comes from a connector older than 6.8.3.
      if (status == 'Pending' && _accept == null && items.any((i) => i['type'] != 'addon'))
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Text('To choose servers and registrars here, update Sahdev on your WHMCS to 6.8.3 or later.', style: tt.bodySmall),
        ),
      if ('${o['fraud_module']}'.isNotEmpty) ...[
        const SizedBox(height: 12),
        Text('Fraud check (${o['fraud_module']})', style: tt.titleMedium),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: SelectableText('${o['fraud_output']}'.isEmpty ? 'No details recorded.' : '${o['fraud_output']}', style: mono(context, tt.bodySmall)),
          ),
        ),
      ],
      const SizedBox(height: 16),
      Wrap(spacing: 8, runSpacing: 8, children: [
        for (final (op, label) in ops)
          op == 'accept'
              ? FilledButton(onPressed: _busy ? null : () => _act(op), child: Text(label))
              : OutlinedButton(onPressed: _busy ? null : () => _act(op), child: Text(label)),
      ]),
      if (_busy) const Padding(padding: EdgeInsets.only(top: 16), child: LinearProgressIndicator()),
    ]);
  }
}
