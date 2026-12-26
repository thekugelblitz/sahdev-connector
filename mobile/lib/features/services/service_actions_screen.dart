import 'package:material_ui/material_ui.dart';

import '../../ui/record_links.dart';
import '../shared/ops_ui.dart';
import '../../ui/sd_ui.dart';
import 'service_actions_api.dart';

/// Server module commands for one service: create, suspend, unsuspend, terminate,
/// reset password and change package. WHMCS runs each through the product's server module.
class ServiceActionsScreen extends StatefulWidget {
  final int serviceId;

  const ServiceActionsScreen({super.key, required this.serviceId});

  @override
  State<ServiceActionsScreen> createState() => _ServiceActionsScreenState();
}

class _ServiceActionsScreenState extends State<ServiceActionsScreen> {
  static const _labels = {
    'create': ('Create on server', Icons.add_circle_outline),
    'suspend': ('Suspend', Icons.pause_circle_outline),
    'unsuspend': ('Unsuspend', Icons.play_circle_outline),
    'terminate': ('Terminate', Icons.delete_forever_outlined),
    'changepw': ('Reset password', Icons.password),
    'changepackage': ('Change package', Icons.swap_horiz),
  };

  final _reason = TextEditingController();
  final _password = TextEditingController();
  Map<String, dynamic>? _service;
  List<Map<String, dynamic>> _commands = [];
  List<Map<String, dynamic>> _products = [];
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _reason.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final res = await ServiceActionsApi.info(context, widget.serviceId);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load the service.');
      if (!res.success) return;
      _service = res.data!['service'] as Map<String, dynamic>;
      _commands = ((res.data!['commands'] as List?) ?? const []).cast<Map<String, dynamic>>();
      _products = ((res.data!['products'] as List?) ?? const []).cast<Map<String, dynamic>>();
    });
  }

  Future<void> _command(String op) async {
    final s = _service!;
    final name = '${s['product']} · ${s['domain']}';
    final server = '${s['server']}'.isEmpty ? 'the server' : '${s['server']}';
    final reason = _reason..clear();
    final password = _password..clear();
    final others = _products.where((p) => p['current'] != true).toList();
    int? productId = others.isEmpty ? null : others.first['id'] as int;
    final current = _products.firstWhere((p) => p['current'] == true, orElse: () => {'name': s['product']})['name'];

    final bool ok;
    switch (op) {
      case 'create':
        ok = await confirmChange(context,
            title: 'Create $name on $server?',
            message: 'Runs the ${s['module']} module\'s Create: the account is set up on $server and the service becomes Active.',
            confirmLabel: 'Create account');
      case 'suspend':
        ok = await confirmChange(context,
            title: 'Suspend $name?',
            message: 'Suspends the account on $server. The client\'s site and email stop working until it is unsuspended.',
            confirmLabel: 'Suspend',
            destructive: true,
            extra: (ctx, _) => TextField(
                  controller: reason,
                  decoration: const InputDecoration(labelText: 'Reason (shown in WHMCS)'),
                ));
      case 'unsuspend':
        ok = await confirmChange(context,
            title: 'Unsuspend $name?', message: 'Unsuspends the account on $server so the site and email work again.', confirmLabel: 'Unsuspend');
      case 'terminate':
        ok = await confirmChange(context,
            title: 'Terminate $name?',
            message: 'Deletes the account from $server, with its files, databases and email. This cannot be undone.',
            confirmLabel: 'Terminate',
            destructive: true,
            typeToConfirm: 'TERMINATE');
      case 'changepw':
        ok = await confirmChange(context,
            title: 'Reset the password for ${s['username']}?',
            message: 'Sets a new password for ${s['username']} on $server and in WHMCS. The old password stops working. '
                'Leave the box empty to generate a strong one.',
            confirmLabel: 'Reset password',
            extra: (ctx, _) => TextField(
                  controller: password,
                  style: mono(ctx),
                  decoration: const InputDecoration(labelText: 'New password (optional, 8 to 64)'),
                ));
      case 'changepackage':
        if (others.isEmpty) {
          showOpsSnack(context, 'No other package in this product group uses the same server module.');
          return;
        }
        ok = await confirmChange(context,
            title: 'Change the package of $name?',
            message: 'Moves the account from $current to the package below on $server. The price and billing cycle '
                'do not change; use an upgrade order to bill the client.',
            confirmLabel: 'Change package',
            extra: (ctx, setState) => DropdownButtonFormField<int>(
                  initialValue: productId,
                  decoration: const InputDecoration(labelText: 'New package'),
                  items: [for (final p in others) DropdownMenuItem(value: p['id'] as int, child: Text('${p['name']}'))],
                  onChanged: (v) => setState(() => productId = v),
                ));
      default:
        return;
    }
    final extra = <String, String>{
      if (op == 'suspend' && reason.text.trim().isNotEmpty) 'reason': reason.text.trim(),
      if (op == 'changepw' && password.text.isNotEmpty) 'password': password.text,
      if (op == 'changepackage' && productId != null) 'product_id': '$productId',
    };
    if (!ok || !mounted) return;

    setState(() => _busy = true);
    final res = await ServiceActionsApi.run(context, widget.serviceId, op, extra: extra);
    if (!mounted) return;
    setState(() => _busy = false);
    if (!res.success) {
      showOpsSnack(context, res.message ?? 'WHMCS refused the command.');
      return;
    }
    if (op == 'changepw' && res.data!['password'] is String) {
      await showSecret(context,
          title: 'New password for ${s['username']}', value: res.data!['password'] as String, note: 'It is shown once. WHMCS keeps it on the service.');
      if (!mounted) return;
    } else {
      showOpsSnack(context, '${_labels[op]!.$1}: done. Service is now ${res.data!['new_status']}.');
    }
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final s = _service;
    return Scaffold(
      appBar: AppBar(title: Text('Service #${widget.serviceId}')),
      body: s == null
          ? (_error != null
              ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load)
              : const SdLoadingList())
          : RefreshIndicator(onRefresh: _load, child: _body(s)),
    );
  }

  Widget _body(Map<String, dynamic> s) {
    final tt = Theme.of(context).textTheme;
    final cs = Theme.of(context).colorScheme;
    return ListView(padding: const EdgeInsets.all(16), children: [
      Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(child: Text('${s['product']}', style: tt.titleLarge)),
              StatusPill('${s['status']}'),
            ]),
            const SizedBox(height: 12),
            InfoRow('Domain', '${s['domain']}', monospace: true),
            InfoRow('Client', '${s['client_name']}', onTap: sdId(s['client_id']) > 0 ? () => sdOpenRecord(context, SdRecord.client, sdId(s['client_id']), name: '${s['client_name']}') : null),
            InfoRow('Group', '${s['group']}'),
            InfoRow('Server', '${s['server']}'),
            InfoRow('Module', '${s['module']}'),
            InfoRow('Username', '${s['username']}', monospace: true),
            InfoRow('Billing', '${s['amount_display']} · ${s['billing_cycle']}', monospace: true),
            InfoRow('Next due', '${s['next_due_date']}', monospace: true),
          ]),
        ),
      ),
      const SizedBox(height: 12),
      Text('Server commands', style: tt.titleMedium),
      Card(
        child: _commands.isEmpty
            ? Padding(
                padding: const EdgeInsets.all(16),
                child: Text('${s['module']}'.isEmpty
                    ? 'This product has no server module, so there is nothing to run.'
                    : 'No commands fit a ${s['status']} service.'),
              )
            : Column(children: [
                for (final c in _commands)
                  ListTile(
                    leading: Icon(_labels[c['op']]?.$2 ?? Icons.settings,
                        color: c['op'] == 'terminate' && c['allowed'] == true ? cs.error : null),
                    title: Text(_labels[c['op']]?.$1 ?? '${c['op']}'),
                    subtitle: c['allowed'] == true ? null : const Text('Your WHMCS or Sahdev role does not allow this.'),
                    enabled: c['allowed'] == true && !_busy,
                    onTap: () => _command('${c['op']}'),
                  ),
              ]),
      ),
      if (_busy) const Padding(padding: EdgeInsets.only(top: 16), child: LinearProgressIndicator()),
    ]);
  }
}
