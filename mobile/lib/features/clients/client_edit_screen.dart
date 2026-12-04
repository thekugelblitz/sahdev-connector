import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';

/// Edits a client's profile as WHMCS's client summary does (UpdateClient as the paired admin):
/// name, company, contact, address, tax ID, status, group, payment method and admin notes.
/// Only the changed fields are sent. Pops `true` after a save.
class ClientEditScreen extends StatefulWidget {
  final int clientId;

  const ClientEditScreen({super.key, required this.clientId});

  @override
  State<ClientEditScreen> createState() => _ClientEditScreenState();
}

class _ClientEditScreenState extends State<ClientEditScreen> {
  static const _text = [
    ('firstname', 'First name'),
    ('lastname', 'Last name'),
    ('companyname', 'Company'),
    ('email', 'Email'),
    ('phonenumber', 'Phone'),
    ('address1', 'Address'),
    ('address2', 'Address line 2'),
    ('city', 'City'),
    ('state', 'State or region'),
    ('postcode', 'Postcode'),
    ('country', 'Country code'),
    ('tax_id', 'Tax ID (GSTIN, VAT)'),
    ('notes', 'Admin notes'),
  ];

  Map<String, dynamic>? _info;
  Map<String, dynamic> _original = {};
  final Map<String, TextEditingController> _fields = {};
  final Map<String, String> _choice = {}; // status, groupid, paymentmethod, currency, language, dropdown custom fields
  final Map<String, bool> _switch = {}; // account switches, email preferences, tickbox custom fields
  String? _error;

  List<Map<String, dynamic>> _listOf(String key) => [for (final i in (_info?[key] as List? ?? const [])) Map<String, dynamic>.from(i as Map)];
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    for (final c in _fields.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _load() async {
    final res = await OpsClient.call(context, 'mobile_client_edit_info', params: {'client_id': '${widget.clientId}'});
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'The profile did not load.');
      if (!res.success) return;
      _info = res.data;
      _original = Map<String, dynamic>.from((res.data!['edit'] as Map?) ?? {});
      for (final (key, _) in _text) {
        _fields[key]?.dispose();
        _fields[key] = TextEditingController(text: '${_original[key] ?? ''}');
      }
      _choice['status'] = '${_original['status'] ?? 'Active'}';
      _choice['groupid'] = '${_original['groupid'] ?? 0}';
      _choice['paymentmethod'] = '${_original['paymentmethod'] ?? ''}';
      if (_original.containsKey('currency')) _choice['currency'] = '${_original['currency']}';
      if (_original.containsKey('language')) _choice['language'] = '${_original['language']}';
      for (final f in [..._listOf('flags'), ..._listOf('email_prefs')]) {
        _switch['${f['key']}'] = _original[f['key']] == true;
      }
      for (final f in _listOf('custom_fields')) {
        final key = '${f['key']}';
        final value = '${_original[key] ?? ''}';
        switch (f['type']) {
          case 'tickbox':
            _switch[key] = value == 'on';
          case 'dropdown':
            _choice[key] = value;
          default:
            _fields[key]?.dispose();
            _fields[key] = TextEditingController(text: value);
        }
      }
    });
  }

  Map<String, String> _changes() {
    final out = <String, String>{};
    _fields.forEach((key, c) {
      final now = key == 'notes' ? c.text : c.text.trim();
      final was = key == 'notes' ? '${_original[key] ?? ''}' : '${_original[key] ?? ''}'.trim();
      if (now != was) out[key] = now;
    });
    _choice.forEach((key, v) {
      if (v != '${_original[key] ?? ''}') out[key] = v;
    });
    _switch.forEach((key, on) {
      if (key.startsWith('cf_')) {
        if (on != (_original[key] == 'on')) out[key] = on ? 'on' : '';
      } else if (on != (_original[key] == true)) {
        out[key] = on ? '1' : '0';
      }
    });
    return out;
  }

  Future<void> _save() async {
    final changes = _changes();
    if (changes.isEmpty) {
      showSdSnack(context, 'Nothing changed.');
      return;
    }
    if (changes.containsKey('email') && !RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(changes['email']!)) {
      showSdSnack(context, 'Enter a valid email address.', error: true);
      return;
    }
    if (changes.containsKey('country') && !RegExp(r'^[A-Za-z]{2}$').hasMatch(changes['country']!)) {
      showSdSnack(context, 'Country is a two-letter code, such as IN or US.', error: true);
      return;
    }
    final labels = {
      for (final (k, l) in _text) k: l.toLowerCase(),
      'status': 'status',
      'groupid': 'client group',
      'paymentmethod': 'payment method',
      'currency': 'currency',
      'language': 'language',
      for (final f in [..._listOf('flags'), ..._listOf('email_prefs')]) '${f['key']}': '${f['label']}'.toLowerCase(),
      for (final f in _listOf('custom_fields')) '${f['key']}': '${f['name']}',
    };
    final closing = changes['status'] == 'Closed';
    final ok = await confirmChange(
      context,
      title: 'Save ${changes.length} change${changes.length == 1 ? '' : 's'}?',
      message: 'Updates the client in WHMCS: ${changes.keys.map((k) => labels[k] ?? k).join(', ')}.'
          '${changes.containsKey('email') ? ' The client signs in with the new email from now on.' : ''}'
          '${closing ? ' Closing the account stops their services from being billed.' : ''}',
      confirmLabel: 'Save',
      destructive: closing,
    );
    if (!ok || !mounted) return;
    setState(() => _saving = true);
    final res = await OpsClient.call(context, 'mobile_client_edit', post: true, params: {'client_id': '${widget.clientId}', ...changes});
    if (!mounted) return;
    setState(() => _saving = false);
    if (res.success) {
      HapticFeedback.mediumImpact();
      showSdSnack(context, 'Profile saved.');
      Navigator.of(context).pop(true);
    } else {
      showSdSnack(context, res.message ?? 'WHMCS did not save the profile.', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final info = _info;
    return Scaffold(
      appBar: AppBar(title: const Text('Edit profile')),
      body: info == null
          ? (_error != null ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load) : const SdLoadingList())
          : info['can_edit'] != true
              ? const OpsMessage('Your WHMCS role does not allow editing clients (Edit Clients Details).', icon: Icons.lock_outline)
              : _form(info),
    );
  }

  Widget _form(Map<String, dynamic> info) {
    final c = context.sd;
    final statuses = [for (final s in (info['statuses'] as List? ?? const [])) '$s'];
    final groups = [for (final g in (info['groups'] as List? ?? const [])) ('${(g as Map)['id']}', '${g['name']}')];
    final gateways = [for (final g in (info['gateways'] as List? ?? const [])) ('${(g as Map)['module']}', '${g['name']}')];
    final name = '${(info['client'] as Map?)?['name'] ?? ''}';
    Widget field(String key, String label, {TextInputType? type, int maxLines = 1, TextCapitalization caps = TextCapitalization.none, bool mono = false}) => Padding(
          padding: const EdgeInsets.only(bottom: 10),
          child: TextField(
            controller: _fields[key],
            keyboardType: type,
            minLines: 1,
            maxLines: maxLines,
            textCapitalization: caps,
            style: mono ? SdText.mono(context, size: 14, color: c.fg) : null,
            decoration: InputDecoration(labelText: label),
          ),
        );
    Widget dropdown(String key, String label, List<(String, String)> items) => Padding(
          padding: const EdgeInsets.only(bottom: 10),
          child: DropdownButtonFormField<String>(
            initialValue: items.any((i) => i.$1 == _choice[key]) ? _choice[key] : null,
            decoration: InputDecoration(labelText: label),
            items: [for (final i in items) DropdownMenuItem(value: i.$1, child: Text(i.$2))],
            onChanged: (v) => setState(() => _choice[key] = v ?? _choice[key]!),
          ),
        );
    Widget toggle(String key, String label, {String hint = ''}) => SwitchListTile(
          contentPadding: EdgeInsets.zero,
          title: Text(label),
          subtitle: hint.isEmpty ? null : Text(hint, style: context.tt.bodySmall),
          value: _switch[key] ?? false,
          onChanged: (v) => setState(() => _switch[key] = v),
        );
    return ListView(
      padding: EdgeInsets.fromLTRB(16, 0, 16, 32 + MediaQuery.paddingOf(context).bottom),
      children: [
        Text('$name · client ${widget.clientId}', style: context.tt.bodyMedium!.copyWith(color: c.mute)),
        const SdSectionTitle('Name and contact'),
        Row(children: [
          Expanded(child: field('firstname', 'First name', caps: TextCapitalization.words)),
          const SizedBox(width: 10),
          Expanded(child: field('lastname', 'Last name', caps: TextCapitalization.words)),
        ]),
        field('companyname', 'Company', caps: TextCapitalization.words),
        field('email', 'Email', type: TextInputType.emailAddress, mono: true),
        field('phonenumber', 'Phone', type: TextInputType.phone, mono: true),
        const SdSectionTitle('Address'),
        field('address1', 'Address'),
        field('address2', 'Address line 2'),
        Row(children: [
          Expanded(child: field('city', 'City', caps: TextCapitalization.words)),
          const SizedBox(width: 10),
          Expanded(child: field('state', 'State or region', caps: TextCapitalization.words)),
        ]),
        Row(children: [
          Expanded(child: field('postcode', 'Postcode', mono: true)),
          const SizedBox(width: 10),
          Expanded(child: field('country', 'Country code', caps: TextCapitalization.characters, mono: true)),
        ]),
        field('tax_id', 'Tax ID (GSTIN, VAT)', mono: true),
        const SdSectionTitle('Account'),
        if (statuses.isNotEmpty) dropdown('status', 'Status', [for (final s in statuses) (s, s)]),
        dropdown('groupid', 'Client group', [('0', 'None'), ...groups]),
        if (gateways.isNotEmpty) dropdown('paymentmethod', 'Payment method', [('', 'WHMCS default'), ...gateways]),
        if (_choice.containsKey('currency') && _listOf('currencies').isNotEmpty)
          dropdown('currency', 'Currency', [for (final cur in _listOf('currencies')) ('${cur['id']}', '${cur['code']}')]),
        if (_choice.containsKey('language') && (info['languages'] as List? ?? const []).isNotEmpty)
          dropdown('language', 'Language', [('', 'WHMCS default'), for (final l in info['languages'] as List) ('$l', '$l'[0].toUpperCase() + '$l'.substring(1))]),
        for (final f in _listOf('flags')) toggle('${f['key']}', '${f['label']}'),
        if (_listOf('email_prefs').isNotEmpty) ...[
          const SdSectionTitle('Emails the client gets'),
          for (final f in _listOf('email_prefs')) toggle('${f['key']}', '${f['label']}'),
        ],
        if (_listOf('custom_fields').isNotEmpty) ...[
          const SdSectionTitle('Custom fields'),
          for (final f in _listOf('custom_fields'))
            switch (f['type']) {
              'tickbox' => toggle('${f['key']}', '${f['name']}', hint: '${f['hint']}'),
              'dropdown' => dropdown('${f['key']}', '${f['name']}', [('', '—'), for (final o in f['options'] as List) ('$o', '$o')]),
              _ => field('${f['key']}', '${f['name']}${f['required'] == true ? ' *' : ''}', maxLines: f['type'] == 'textarea' ? 5 : 1, type: f['type'] == 'link' ? TextInputType.url : null),
            },
        ],
        const SdSectionTitle('Admin notes'),
        field('notes', 'Only staff see these', maxLines: 8),
        const SizedBox(height: 12),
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
