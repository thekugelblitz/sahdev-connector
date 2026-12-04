import 'package:material_ui/material_ui.dart';

import '../../ui/record_links.dart';
import '../shared/ops_ui.dart';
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
      if (res.success) _order = res.data!['order'] as Map<String, dynamic>;
    });
  }

  Future<void> _act(String op) async {
    final o = _order!;
    final who = '${o['client_name']}';
    var sendEmail = true;
    // WHMCS's order page lets staff place each new service on a server and each new domain
    // with a registrar before accepting. An older connector sends no "accept" block.
    final accept = (o['accept'] as Map?)?.cast<String, dynamic>();
    final serverOpts = (accept?['servers'] as Map?)?.cast<String, dynamic>() ?? const {};
    final registrars = ((accept?['registrars'] as List?) ?? const []).cast<Map>();
    final items = ((o['items'] as List?) ?? const []).cast<Map<String, dynamic>>();
    List<Map> serversOf(Map i) => ((serverOpts['${i['module']}'] as List?) ?? const []).cast<Map>();
    final newServices = accept == null
        ? const <Map<String, dynamic>>[]
        : items.where((i) => i['type'] == 'service' && i['status'] == 'Pending' && serversOf(i).isNotEmpty).toList();
    final newDomains = accept == null
        ? const <Map<String, dynamic>>[]
        : items.where((i) => i['type'] == 'domain' && '${i['status']}'.startsWith('Pending')).toList();
    final server = <int, int>{
      for (final s in newServices)
        sdId(s['id']): serversOf(s).any((v) => sdId(v['id']) == sdId(s['server_id']))
            ? sdId(s['server_id'])
            : sdId((serversOf(s).firstWhere((v) => v['disabled'] != true, orElse: () => serversOf(s).first))['id']),
    };
    final registrar = <int, String>{
      for (final d in newDomains)
        sdId(d['id']): registrars.any((r) => r['module'] == d['registrar']) ? '${d['registrar']}' : '',
    };
    var autosetup = true;
    var sendRegistrar = true;
    final picking = newServices.isNotEmpty || newDomains.isNotEmpty;
    final texts = <String, (String, String, String)>{
      'accept': (
        'Accept order #${o['id']}?',
        picking
            ? 'Accepts the order for $who with the choices below, as on WHMCS\'s order page.'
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
                for (final s in newServices) ...[
                  DropdownButtonFormField<int>(
                    key: Key('accept-server-${s['id']}'),
                    initialValue: server[sdId(s['id'])],
                    isExpanded: true,
                    decoration: InputDecoration(labelText: 'Server · ${s['title']}', helperText: '${s['subtitle']}'.split(' · ').first),
                    items: [
                      for (final v in serversOf(s))
                        DropdownMenuItem(
                          value: sdId(v['id']),
                          child: Text(v['disabled'] == true ? '${v['name']} · disabled' : '${v['name']}', overflow: TextOverflow.ellipsis),
                        ),
                    ],
                    onChanged: (v) => setState(() => server[sdId(s['id'])] = v!),
                  ),
                  const SizedBox(height: 12),
                ],
                for (final d in newDomains) ...[
                  DropdownButtonFormField<String>(
                    key: Key('accept-registrar-${d['id']}'),
                    initialValue: registrar[sdId(d['id'])],
                    isExpanded: true,
                    decoration: InputDecoration(labelText: 'Registrar · ${d['title']}'),
                    items: [
                      const DropdownMenuItem(value: '', child: Text('None')),
                      for (final r in registrars) DropdownMenuItem(value: '${r['module']}', child: Text('${r['name']}', overflow: TextOverflow.ellipsis)),
                    ],
                    onChanged: (v) => setState(() => registrar[sdId(d['id'])] = v ?? ''),
                  ),
                  const SizedBox(height: 12),
                ],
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
              for (final e in server.entries) 'server_${e.key}': '${e.value}',
              for (final e in registrar.entries) 'registrar_${e.key}': e.value,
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
                : const Center(child: CircularProgressIndicator()))
            : RefreshIndicator(onRefresh: _load, child: _body(o)),
      ),
    );
  }

  Widget _body(Map<String, dynamic> o) {
    final tt = Theme.of(context).textTheme;
    final status = '${o['status']}';
    final items = ((o['items'] as List?) ?? const []).cast<Map<String, dynamic>>();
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
          for (final i in items)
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
        ]),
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
