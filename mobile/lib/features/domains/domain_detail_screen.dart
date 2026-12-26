import 'package:material_ui/material_ui.dart';

import '../../ui/record_links.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';
import '../../ui/sd_ui.dart';
import 'domains_api.dart';
import 'domains_screen.dart';

class DomainDetailScreen extends StatefulWidget {
  final int domainId;

  const DomainDetailScreen({super.key, required this.domainId});

  @override
  State<DomainDetailScreen> createState() => _DomainDetailScreenState();
}

class _DomainDetailScreenState extends State<DomainDetailScreen> {
  final _nameservers = TextEditingController();
  Map<String, dynamic>? _domain;
  Map<String, dynamic>? _live;
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _nameservers.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final res = await DomainsApi.detail(context, widget.domainId);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load the domain.');
      if (res.success) {
        _domain = res.data!['domain'] as Map<String, dynamic>;
        _live = res.data!['registrar_live'] as Map<String, dynamic>?;
      }
    });
  }

  String get _name => '${_domain!['domain']}';
  String get _registrar => '${_domain!['registrar']}';

  Future<void> _run(Future<OpsResult> Function() call, String done) async {
    setState(() => _busy = true);
    final res = await call();
    if (!mounted) return;
    setState(() => _busy = false);
    if (!res.success) {
      showOpsSnack(context, res.message ?? 'The registrar refused the change.');
      return;
    }
    showOpsSnack(context, done);
    _load();
  }

  Future<void> _lock(bool lock) async {
    final ok = await confirmChange(
      context,
      title: lock ? 'Lock $_name?' : 'Unlock $_name?',
      message: lock
          ? 'Turns the registrar lock on at $_registrar. The domain cannot be transferred away while locked.'
          : 'Turns the registrar lock off at $_registrar. Anyone with the EPP code can then start a transfer away.',
      confirmLabel: lock ? 'Lock domain' : 'Unlock domain',
      destructive: !lock,
    );
    if (ok && mounted) await _run(() => DomainsApi.act(context, widget.domainId, lock ? 'lock' : 'unlock'), lock ? 'Domain locked' : 'Domain unlocked');
  }

  Future<void> _editNameservers() async {
    final current = ((_live?['nameservers'] as List?) ?? const []).cast<String>();
    final controller = _nameservers..text = current.join('\n');
    final ok = await confirmChange(
      context,
      title: 'Nameservers for $_name',
      message: 'Replaces the nameservers at $_registrar. Websites and email follow the new nameservers, '
          'which can take a few hours to spread. One per line, 2 to 5.',
      confirmLabel: 'Save nameservers',
      extra: (ctx, setState) => TextField(
        key: const Key('ops-nameservers'),
        controller: controller,
        minLines: 2,
        maxLines: 5,
        style: mono(ctx),
        decoration: const InputDecoration(),
      ),
    );
    final list = controller.text.split(RegExp(r'[\s,]+')).where((s) => s.isNotEmpty).toList();
    if (ok && mounted) await _run(() => DomainsApi.setNameservers(context, widget.domainId, list), 'Nameservers saved');
  }

  Future<void> _renew() async {
    final ok = await confirmChange(
      context,
      title: 'Renew $_name now?',
      message: 'Sends a renewal for ${_domain!['period_years']} year(s) to $_registrar right away. The registrar '
          'charges your reseller account. WHMCS does not create or charge an invoice for this.',
      confirmLabel: 'Renew at registrar',
    );
    if (ok && mounted) await _run(() => DomainsApi.act(context, widget.domainId, 'renew'), 'Renewal sent to $_registrar');
  }

  Future<void> _epp() async {
    final ok = await confirmChange(
      context,
      title: 'Get the EPP code for $_name?',
      message: 'Asks $_registrar for the transfer (EPP) code. Some registrars show it here; others email it to '
          'the domain owner. Anyone with this code can move the domain to another registrar.',
      confirmLabel: 'Get EPP code',
    );
    if (!ok || !mounted) return;
    setState(() => _busy = true);
    final res = await DomainsApi.act(context, widget.domainId, 'epp');
    if (!mounted) return;
    setState(() => _busy = false);
    if (!res.success) {
      showOpsSnack(context, res.message ?? 'The registrar refused the request.');
      return;
    }
    final code = res.data!['epp_code'] as String?;
    if (code == null || code.isEmpty) {
      showOpsSnack(context, 'The registrar emails the EPP code to the domain owner.');
      return;
    }
    await showSecret(context, title: 'EPP code for $_name', value: code, note: 'Share it only with the domain owner.');
  }

  @override
  Widget build(BuildContext context) {
    final d = _domain;
    return Scaffold(
      appBar: AppBar(title: Text(d == null ? 'Domain' : _name)),
      body: d == null
          ? (_error != null
              ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load)
              : const SdLoadingList())
          : RefreshIndicator(onRefresh: _load, child: _body(d)),
    );
  }

  Widget _body(Map<String, dynamic> d) {
    final tt = Theme.of(context).textTheme;
    final live = _live;
    final lock = live?['lock'] as String?;
    final nameservers = ((live?['nameservers'] as List?) ?? const []).cast<String>();
    return ListView(padding: const EdgeInsets.all(16), children: [
      Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(child: Text(_name, style: mono(context, tt.titleLarge))),
              StatusPill('${d['status']}'),
            ]),
            const SizedBox(height: 8),
            expiryPill((d['days_left'] as num?)?.toInt()),
            const SizedBox(height: 12),
            InfoRow('Client', '${d['client_name']}', onTap: sdId(d['client_id']) > 0 ? () => sdOpenRecord(context, SdRecord.client, sdId(d['client_id']), name: '${d['client_name']}') : null),
            InfoRow('Registrar', _registrar),
            InfoRow('Registered', '${d['registration_date']}', monospace: true),
            InfoRow('Expires', '${d['expiry_date']}', monospace: true),
            InfoRow('Next due', '${d['next_due_date']}', monospace: true),
            InfoRow('Renewal price', '${d['recurring_display']} / ${d['period_years']} yr', monospace: true),
            InfoRow('Auto-renew', d['auto_renew'] == true ? 'On' : 'Off'),
            InfoRow('ID protection', d['id_protection'] == true ? 'On' : 'Off'),
          ]),
        ),
      ),
      const SizedBox(height: 12),
      Text('At the registrar', style: tt.titleMedium),
      Card(
        child: live == null
            ? Padding(
                padding: const EdgeInsets.all(16),
                child: Text(_registrar.isEmpty
                    ? 'No registrar module is set for this domain in WHMCS.'
                    : 'Lock, nameservers, renewal and EPP code need the WHMCS permission "Perform Registrar Operations".'),
              )
            : Column(children: [
                if (live['error'] != null)
                  ListTile(leading: const Icon(Icons.error_outline), title: Text('${live['error']}')),
                ListTile(
                  leading: Icon(lock == 'unlocked' ? Icons.lock_open : Icons.lock_outline),
                  title: const Text('Registrar lock'),
                  subtitle: lock == null ? const Text('Unknown') : null,
                  trailing: Wrap(crossAxisAlignment: WrapCrossAlignment.center, spacing: 8, children: [
                    if (lock != null) StatusPill(lock == 'locked' ? 'Locked' : 'Unlocked', tone: lock == 'locked' ? OpsTone.ok : OpsTone.warn),
                    TextButton(
                      onPressed: _busy ? null : () => _lock(lock != 'locked'),
                      child: Text(lock == 'locked' ? 'Unlock' : 'Lock'),
                    ),
                  ]),
                ),
                const Divider(height: 1),
                ListTile(
                  leading: const Icon(Icons.dns_outlined),
                  title: const Text('Nameservers'),
                  subtitle: Text(nameservers.isEmpty ? 'None returned' : nameservers.join('\n'), style: mono(context, tt.bodySmall)),
                  trailing: TextButton(onPressed: _busy ? null : _editNameservers, child: const Text('Edit')),
                ),
                const Divider(height: 1),
                Padding(
                  padding: const EdgeInsets.all(12),
                  child: Wrap(spacing: 8, runSpacing: 8, children: [
                    OutlinedButton.icon(onPressed: _busy ? null : _renew, icon: const Icon(Icons.autorenew), label: const Text('Renew now')),
                    OutlinedButton.icon(onPressed: _busy ? null : _epp, icon: const Icon(Icons.key_outlined), label: const Text('Get EPP code')),
                  ]),
                ),
              ]),
      ),
      if (_busy) const Padding(padding: EdgeInsets.only(top: 16), child: LinearProgressIndicator()),
    ]);
  }
}
