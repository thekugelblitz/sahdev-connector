import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';
import '../features/feature_registry.dart';
import '../providers/auth_provider.dart';
import '../services/api_service.dart';
import '../ui/sd_ui.dart';

/// One hosting service: usage, server, nameservers, billing, and the actions staff take
/// on it (control panel sign-in, suspend, change status). Every change asks first.
class ServiceDetailModal extends StatefulWidget {
  final Map<String, dynamic> service;
  final VoidCallback? onViewClient;
  final VoidCallback? onServiceUpdated;
  final String? baseUrl;
  final String? token;

  const ServiceDetailModal({super.key, required this.service, this.onViewClient, this.onServiceUpdated, this.baseUrl, this.token});

  static void show(
    BuildContext context,
    Map<String, dynamic> service, {
    VoidCallback? onViewClient,
    VoidCallback? onServiceUpdated,
    String? baseUrl,
    String? token,
  }) {
    showSdSheet(
      context,
      expand: true,
      builder: (_) => ServiceDetailModal(
        service: service,
        onViewClient: onViewClient,
        onServiceUpdated: onServiceUpdated,
        baseUrl: baseUrl,
        token: token,
      ),
    );
  }

  @override
  State<ServiceDetailModal> createState() => _ServiceDetailModalState();
}

class _ServiceDetailModalState extends State<ServiceDetailModal> {
  final ApiService _api = ApiService();
  late Map<String, dynamic> _s;
  bool _updating = false;
  bool _launchingSso = false;

  @override
  void initState() {
    super.initState();
    _s = Map<String, dynamic>.from(widget.service);
  }

  (String?, String?) _creds() {
    final auth = context.read<AuthProvider>();
    return (widget.baseUrl ?? auth.baseUrl, widget.token ?? auth.token);
  }

  String _v(List<String> keys, [String fallback = '']) {
    for (final k in keys) {
      final v = _s[k]?.toString();
      if (v != null && v.isNotEmpty) return v;
    }
    return fallback;
  }

  int _n(List<String> keys) {
    for (final k in keys) {
      final v = int.tryParse('${_s[k] ?? ''}');
      if (v != null) return v;
    }
    return 0;
  }

  String _mb(int mb) => mb <= 0 ? 'unlimited' : (mb >= 1024 ? '${(mb / 1024).toStringAsFixed(1)} GB' : '$mb MB');

  Future<void> _sso() async {
    final id = int.tryParse('${_s['id']}');
    final (base, tok) = _creds();
    if (id == null || base == null || tok == null) return;
    HapticFeedback.lightImpact();
    setState(() => _launchingSso = true);
    try {
      final res = await _api.getServiceSsoUrl(baseUrl: base, token: tok, serviceId: id);
      if (!mounted) return;
      final url = res.data?['sso_url']?.toString();
      if (res.success && url != null) {
        final ok = await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
        if (!ok && mounted) showSdSnack(context, 'No browser on this phone could open the sign-in link.', error: true);
      } else {
        showSdSnack(context, res.message ?? 'The control panel did not return a sign-in link.', error: true);
      }
    } catch (_) {
      if (mounted) showSdSnack(context, 'No connection. Check the network and try again.', error: true);
    } finally {
      if (mounted) setState(() => _launchingSso = false);
    }
  }

  Future<void> _openSite(String domain) async {
    final url = domain.startsWith('http') ? domain : 'https://$domain';
    try {
      final ok = await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
      if (!ok && mounted) showSdSnack(context, 'Could not open $url');
    } catch (_) {}
  }

  Future<void> _setStatus(String target) async {
    final id = int.tryParse('${_s['id']}');
    final (base, tok) = _creds();
    if (id == null || base == null || tok == null) return;
    final domain = _v(['domain'], 'this service');

    String? reason;
    if (target.toLowerCase() == 'suspended') {
      reason = await showSdSheet<String>(context, builder: (_) => _SuspendForm(domain: domain));
      if (reason == null) return;
    } else {
      final effects = {
        'active': 'The website and mail start working again.',
        'terminated': 'The account is removed from the server. This cannot be undone.',
        'cancelled': 'Billing stops and the service is marked cancelled in WHMCS.',
        'pending': 'The service is marked pending in WHMCS.',
      };
      final ok = await showSdConfirm(
        context,
        title: 'Set $domain to $target?',
        message: effects[target.toLowerCase()] ?? 'The status changes in WHMCS.',
        confirmLabel: target == 'Active' ? 'Unsuspend' : 'Set to $target',
        destructive: target == 'Terminated',
      );
      if (!ok) return;
    }

    setState(() => _updating = true);
    try {
      final res = await _api.updateServiceStatus(baseUrl: base, token: tok, serviceId: id, status: target, reason: reason);
      if (!mounted) return;
      if (res.success) {
        HapticFeedback.mediumImpact();
        setState(() {
          _s['domainstatus'] = target;
          _s['status'] = target;
        });
        showSdSnack(context, '$domain is now ${target.toLowerCase()}.');
        widget.onServiceUpdated?.call();
      } else {
        showSdSnack(context, res.message ?? 'The status did not change. Try again.', error: true);
      }
    } catch (_) {
      if (mounted) showSdSnack(context, 'No connection. Nothing was changed.', error: true);
    } finally {
      if (mounted) setState(() => _updating = false);
    }
  }

  void _chooseStatus(String current) {
    showSdSheet(
      context,
      builder: (ctx) => SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text('Change status', style: ctx.tt.titleLarge),
            const SizedBox(height: 12),
            SdPanel(children: [
              for (final opt in const ['Active', 'Suspended', 'Pending', 'Cancelled', 'Terminated'])
                ListTile(
                  title: Text(opt),
                  trailing: opt.toLowerCase() == current.toLowerCase() ? Icon(Icons.check_rounded, color: ctx.sd.ok) : null,
                  onTap: () {
                    Navigator.pop(ctx);
                    if (opt.toLowerCase() != current.toLowerCase()) _setStatus(opt);
                  },
                ),
            ]),
          ]),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final product = _v(['product_name'], 'Hosting service');
    final domain = _v(['domain']);
    final status = _v(['status', 'domainstatus'], 'Active');
    final suspended = status.toLowerCase() == 'suspended';
    final hasSso = _s['has_sso'] == true || '${_s['has_sso']}' == '1';
    final diskUsed = _n(['disk_usage', 'diskusage']);
    final diskLimit = _n(['disk_limit', 'disklimit']);
    final bwUsed = _n(['bw_usage', 'bwusage']);
    final bwLimit = _n(['bw_limit', 'bwlimit']);
    final ns = [
      _v(['nameserver1']),
      _v(['nameserver2'])
    ].where((v) => v.isNotEmpty).toList();
    final server = [
      _v(['server_hostname']),
      _v(['server_name'])
    ].firstWhere((v) => v.isNotEmpty, orElse: () => '');

    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: EdgeInsets.fromLTRB(16, 0, 16, 28 + MediaQuery.paddingOf(context).bottom),
      children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              if (domain.isNotEmpty) Text(domain, style: SdText.mono(context, size: 18, color: c.fg, weight: FontWeight.w500)),
              const SizedBox(height: 4),
              Text('$product · ${_v(['client_name'], 'Client')}', style: context.tt.bodyMedium!.copyWith(color: c.mute)),
            ]),
          ),
          const SizedBox(width: 8),
          GestureDetector(onTap: () => _chooseStatus(status), child: SdPill(status, tone: sdToneForStatus(status), large: true)),
        ]),
        const SizedBox(height: 16),
        Row(children: [
          if (domain.isNotEmpty) ...[
            Expanded(
              flex: 2,
              child: OutlinedButton.icon(
                onPressed: () => _openSite(domain),
                icon: const Icon(Icons.open_in_new_rounded, size: 18),
                label: const Text('Website'),
              ),
            ),
            const SizedBox(width: 8),
          ],
          Expanded(
            flex: 3,
            child: FilledButton.icon(
              onPressed: !hasSso || _launchingSso ? null : _sso,
              icon: _launchingSso
                  ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : const Icon(Icons.login_rounded, size: 18),
              label: Text(hasSso ? 'Control panel' : 'No panel sign-in'),
            ),
          ),
        ]),
        if (diskLimit > 0 || diskUsed > 0 || bwLimit > 0 || bwUsed > 0) ...[
          const SdSectionTitle('Usage'),
          SdPanel(padding: const EdgeInsets.all(16), divided: false, children: [
            _Usage(label: 'Disk', used: diskUsed, limit: diskLimit, fmt: _mb),
            const SizedBox(height: 14),
            _Usage(label: 'Bandwidth this month', used: bwUsed, limit: bwLimit, fmt: _mb),
          ]),
        ],
        const SdSectionTitle('Server'),
        SdPanel(children: [
          SdKV('Server', server, mono: true),
          SdKV('Server IP', _v(['server_ip']), mono: true),
          if (_v(['dedicated_ip', 'dedicatedip']).isNotEmpty) SdKV('Dedicated IP', _v(['dedicated_ip', 'dedicatedip']), mono: true),
          SdKV('Username', _v(['username']), mono: true),
          for (var i = 0; i < ns.length; i++) SdKV('Nameserver ${i + 1}', ns[i], mono: true),
        ]),
        const SdSectionTitle('Billing'),
        SdPanel(children: [
          SdKV('Price', '${_v(['price', 'amount'], '0.00')} / ${_v(['billing_cycle', 'billingcycle'], 'Monthly').toLowerCase()}',
              mono: true),
          SdKV('Next due', _v(['next_due_date', 'nextduedate']), mono: true),
          SdKV('Registered', _v(['reg_date', 'regdate']), mono: true),
          SdKV('Pays by', _v(['payment_method', 'paymentmethod'])),
        ]),
        if (widget.onViewClient != null) ...[
          const SdSectionTitle('Client'),
          SdPanel(children: [
            SdRow(
              onTap: () {
                Navigator.pop(context);
                widget.onViewClient!();
              },
              child: Row(children: [
                SdAvatar(_v(['client_name'], 'Client'), email: _v(['client_email']), size: 36),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(_v(['client_name'], 'Client'), style: context.tt.titleSmall),
                    if (_v(['client_email']).isNotEmpty) Text(_v(['client_email']), style: SdText.mono(context)),
                  ]),
                ),
                Icon(Icons.chevron_right_rounded, color: c.mute),
              ]),
            ),
          ]),
        ],
        const SizedBox(height: 24),
        if (_updating)
          const Center(child: Padding(padding: EdgeInsets.all(8), child: CircularProgressIndicator()))
        else
          Row(children: [
            Expanded(
              child: OutlinedButton(
                onPressed: () => _setStatus(suspended ? 'Active' : 'Suspended'),
                style: OutlinedButton.styleFrom(foregroundColor: suspended ? c.ok : c.bad),
                child: Text(suspended ? 'Unsuspend' : 'Suspend'),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(child: OutlinedButton(onPressed: () => _chooseStatus(status), child: const Text('Other status'))),
          ]),
        if (!_updating && int.tryParse('${_s['id']}') != null) ...[
          const SizedBox(height: 8),
          Row(children: [
            Expanded(
              child: OutlinedButton.icon(
                onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                  builder: (_) => featureRecordScreens['service_edit']!(int.parse('${_s['id']}')),
                )),
                icon: const Icon(Icons.edit_outlined, size: 18),
                label: const Text('Edit service'),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: OutlinedButton.icon(
                onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                  builder: (_) => featureRecordScreens['service_actions']!(int.parse('${_s['id']}')),
                )),
                icon: const Icon(Icons.dns_outlined, size: 18),
                label: const Text('Server commands'),
              ),
            ),
          ]),
        ],
      ],
    );
  }
}

class _Usage extends StatelessWidget {
  final String label;
  final int used;
  final int limit;
  final String Function(int) fmt;
  const _Usage({required this.label, required this.used, required this.limit, required this.fmt});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final ratio = limit > 0 ? (used / limit).clamp(0.0, 1.0) : 0.0;
    final high = ratio >= 0.85;
    return Semantics(
      label: '$label ${fmt(used)} of ${fmt(limit)}',
      child: ExcludeSemantics(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Expanded(child: Text(label, style: context.tt.labelMedium)),
            Text('${fmt(used)} of ${fmt(limit)}', style: SdText.mono(context, color: high ? c.warn : c.mute)),
          ]),
          const SizedBox(height: 6),
          ClipRRect(
            borderRadius: BorderRadius.circular(4),
            child: TweenAnimationBuilder<double>(
              tween: Tween(begin: 0, end: ratio),
              duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 600),
              curve: Curves.easeOutCubic,
              builder: (_, v, __) =>
                  LinearProgressIndicator(value: limit > 0 ? v : 0, minHeight: 8, color: high ? c.warn : c.brand, backgroundColor: c.sand),
            ),
          ),
        ]),
      ),
    );
  }
}

class _SuspendForm extends StatefulWidget {
  final String domain;
  const _SuspendForm({required this.domain});

  @override
  State<_SuspendForm> createState() => _SuspendFormState();
}

class _SuspendFormState extends State<_SuspendForm> {
  final _reason = TextEditingController(text: 'Overdue invoice');

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Suspend ${widget.domain}?', style: context.tt.titleLarge),
          const SizedBox(height: 8),
          Text('The website and mail stop until it is unsuspended. WHMCS emails the client the reason.',
              style: context.tt.bodyMedium!.copyWith(color: c.mute)),
          const SizedBox(height: 16),
          TextField(
              controller: _reason,
              decoration: const InputDecoration(labelText: 'Reason'),
              textCapitalization: TextCapitalization.sentences),
          const SizedBox(height: 16),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: c.bad, foregroundColor: c.onBad),
            onPressed: () => Navigator.pop(context, _reason.text.trim()),
            child: const Text('Suspend'),
          ),
        ]),
      ),
    );
  }
}
