import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_ui.dart';
import 'service_actions_api.dart';

/// Edits a service's WHMCS record, as WHMCS's own service page does (UpdateClientProduct).
/// Changes WHMCS only: the server account is changed by the module commands. Pops `true` after a save.
class ServiceEditScreen extends StatefulWidget {
  final int serviceId;

  const ServiceEditScreen({super.key, required this.serviceId});

  @override
  State<ServiceEditScreen> createState() => _ServiceEditScreenState();
}

class _ServiceEditScreenState extends State<ServiceEditScreen> {
  static const _textFields = [
    ('domain', 'Domain'),
    ('username', 'Username'),
    ('dedicated_ip', 'Dedicated IP'),
  ];
  static final _money = [FilteringTextInputFormatter.allow(RegExp(r'^\d*\.?\d{0,2}'))];

  Map<String, dynamic>? _info;
  Map<String, dynamic> _original = {};
  final Map<String, TextEditingController> _text = {};
  final Map<String, String> _choice = {}; // dates, cycle, gateway, server
  bool _overrideSuspend = false;
  String? _error;
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    for (final c in _text.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _load() async {
    final res = await ServiceActionsApi.info(context, widget.serviceId);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'The service did not load.');
      if (!res.success) return;
      _info = res.data;
      final e = Map<String, dynamic>.from((res.data!['edit'] as Map?) ?? {});
      _original = e;
      for (final key in ['domain', 'username', 'dedicated_ip', 'assigned_ips', 'firstpaymentamount', 'recurringamount', 'notes']) {
        _text[key]?.dispose();
        _text[key] = TextEditingController(text: '${e[key] ?? ''}');
      }
      for (final key in ['regdate', 'nextduedate', 'overidesuspenduntil', 'billingcycle', 'paymentmethod']) {
        _choice[key] = '${e[key] ?? ''}';
      }
      _choice['server_id'] = '${e['server_id'] ?? 0}';
      _overrideSuspend = e['overideautosuspend'] == true;
    });
  }

  /// Only what changed, in the connector's field names.
  Map<String, String> _changes() {
    final out = <String, String>{};
    _text.forEach((key, c) {
      if (c.text.trim() != '${_original[key] ?? ''}'.trim()) out[key] = c.text.trim();
    });
    _choice.forEach((key, v) {
      if (v != '${_original[key] ?? ''}') out[key] = v;
    });
    if (_overrideSuspend != (_original['overideautosuspend'] == true)) out['overideautosuspend'] = _overrideSuspend ? '1' : '0';
    return out;
  }

  Future<void> _pickDate(String key) async {
    final picked = await showDatePicker(
      context: context,
      initialDate: DateTime.tryParse(_choice[key] ?? '') ?? DateTime.now(),
      firstDate: DateTime(2000),
      lastDate: DateTime(2100),
    );
    if (picked == null) return;
    setState(() => _choice[key] = '${picked.year.toString().padLeft(4, '0')}-${picked.month.toString().padLeft(2, '0')}-${picked.day.toString().padLeft(2, '0')}');
  }

  Future<void> _save() async {
    final changes = _changes();
    if (changes.isEmpty) {
      showSdSnack(context, 'Nothing changed.');
      return;
    }
    final names = {
      'domain': 'domain', 'username': 'username', 'dedicated_ip': 'dedicated IP', 'assigned_ips': 'assigned IPs',
      'firstpaymentamount': 'first payment', 'recurringamount': 'recurring amount', 'notes': 'admin notes',
      'regdate': 'registration date', 'nextduedate': 'next due date', 'overidesuspenduntil': 'suspend override date',
      'billingcycle': 'billing cycle', 'paymentmethod': 'payment method', 'server_id': 'server', 'overideautosuspend': 'auto-suspend override',
    };
    final serverSide = changes.keys.any((k) => ['domain', 'username', 'server_id'].contains(k));
    final ok = await confirmChange(
      context,
      title: 'Save ${changes.length} change${changes.length == 1 ? '' : 's'}?',
      message: 'Updates the WHMCS record: ${changes.keys.map((k) => names[k] ?? k).join(', ')}.'
          '${serverSide ? ' The account on the server is not changed; use the server\'s own tools or a module command for that.' : ''}',
      confirmLabel: 'Save',
    );
    if (!ok || !mounted) return;
    setState(() => _saving = true);
    final res = await ServiceActionsApi.edit(context, widget.serviceId, changes);
    if (!mounted) return;
    setState(() => _saving = false);
    if (res.success) {
      HapticFeedback.mediumImpact();
      showSdSnack(context, 'Service saved.');
      Navigator.of(context).pop(true);
    } else {
      showSdSnack(context, res.message ?? 'WHMCS did not save the service.', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final info = _info;
    return Scaffold(
      appBar: AppBar(title: Text('Edit service #${widget.serviceId}')),
      body: info == null
          ? (_error != null ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load) : const SdLoadingList())
          : _form(info),
    );
  }

  Widget _form(Map<String, dynamic> info) {
    final c = context.sd;
    final s = Map<String, dynamic>.from((info['service'] as Map?) ?? {});
    if (info['can_edit'] != true) {
      return const OpsMessage('Your WHMCS role does not allow editing services (Edit Clients Products/Services).', icon: Icons.lock_outline);
    }
    final cycles = ((info['billing_cycles'] as List?) ?? const []).map((e) => '$e').toList();
    final gateways = ((info['gateways'] as List?) ?? const []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
    final servers = ((info['servers'] as List?) ?? const []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
    Widget dateRow(String key, String label) => ListTile(
          title: Text(label),
          trailing: Text((_choice[key] ?? '').isEmpty ? '—' : _choice[key]!, style: mono(context)),
          onTap: () => _pickDate(key),
        );
    return ListView(
      padding: EdgeInsets.fromLTRB(16, 0, 16, 32 + MediaQuery.paddingOf(context).bottom),
      children: [
        Text('${s['product'] ?? ''} · ${s['client_name'] ?? ''}', style: context.tt.bodyMedium!.copyWith(color: c.mute)),
        const SdSectionTitle('Account'),
        for (final (key, label) in _textFields) ...[
          TextField(controller: _text[key], style: key == 'domain' ? null : mono(context), decoration: InputDecoration(labelText: label)),
          const SizedBox(height: 10),
        ],
        TextField(controller: _text['assigned_ips'], minLines: 1, maxLines: 4, style: mono(context), decoration: const InputDecoration(labelText: 'Assigned IPs (one per line)')),
        if (servers.isNotEmpty) ...[
          const SizedBox(height: 10),
          DropdownButtonFormField<String>(
            initialValue: servers.any((sv) => '${sv['id']}' == _choice['server_id']) ? _choice['server_id'] : null,
            decoration: const InputDecoration(labelText: 'Server'),
            items: [
              for (final sv in servers)
                DropdownMenuItem(value: '${sv['id']}', child: Text('${sv['name']}${sv['disabled'] == true ? ' (disabled)' : ''}')),
            ],
            onChanged: (v) => setState(() => _choice['server_id'] = v ?? _choice['server_id']!),
          ),
        ],
        const SdSectionTitle('Billing'),
        SdPanel(children: [
          dateRow('regdate', 'Registration date'),
          dateRow('nextduedate', 'Next due date'),
        ]),
        const SizedBox(height: 10),
        if (cycles.isNotEmpty)
          DropdownButtonFormField<String>(
            initialValue: cycles.contains(_choice['billingcycle']) ? _choice['billingcycle'] : null,
            decoration: const InputDecoration(labelText: 'Billing cycle'),
            items: [for (final cy in cycles) DropdownMenuItem(value: cy, child: Text(cy))],
            onChanged: (v) => setState(() => _choice['billingcycle'] = v ?? _choice['billingcycle']!),
          ),
        const SizedBox(height: 10),
        Row(children: [
          Expanded(
            child: TextField(
              controller: _text['firstpaymentamount'],
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              inputFormatters: _money,
              style: mono(context),
              decoration: const InputDecoration(labelText: 'First payment'),
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: TextField(
              controller: _text['recurringamount'],
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              inputFormatters: _money,
              style: mono(context),
              decoration: const InputDecoration(labelText: 'Recurring amount'),
            ),
          ),
        ]),
        if (gateways.isNotEmpty) ...[
          const SizedBox(height: 10),
          DropdownButtonFormField<String>(
            initialValue: gateways.any((g) => g['module'] == _choice['paymentmethod']) ? _choice['paymentmethod'] : null,
            decoration: const InputDecoration(labelText: 'Payment method'),
            items: [for (final g in gateways) DropdownMenuItem(value: '${g['module']}', child: Text('${g['name']}'))],
            onChanged: (v) => setState(() => _choice['paymentmethod'] = v ?? _choice['paymentmethod']!),
          ),
        ],
        const SdSectionTitle('Automation'),
        SdPanel(children: [
          SwitchListTile(
            value: _overrideSuspend,
            onChanged: (v) => setState(() => _overrideSuspend = v),
            title: const Text('Override auto-suspend'),
            subtitle: const Text('WHMCS does not suspend this service for non-payment'),
          ),
          if (_overrideSuspend) dateRow('overidesuspenduntil', 'Until'),
        ]),
        const SdSectionTitle('Admin notes'),
        TextField(controller: _text['notes'], minLines: 2, maxLines: 8, decoration: const InputDecoration(hintText: 'Only staff see these')),
        const SizedBox(height: 20),
        FilledButton(
          onPressed: _saving ? null : _save,
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          child: _saving
              ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
              : const Text('Save'),
        ),
      ],
    );
  }
}
