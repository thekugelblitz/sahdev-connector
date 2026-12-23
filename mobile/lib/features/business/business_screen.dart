import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'biz_widgets.dart';
import 'business_api.dart';
import 'findings_view.dart';
import 'report_charts.dart';
import 'report_view.dart';

/// Business reports on the phone (connector 6.10.30+): the tabs the connector lists, in its order. The view
/// (rates, currency, period) is kept while the screen is open and sent with every request.
class BusinessScreen extends StatefulWidget {
  /// The tab to open first, such as `brief` from the morning push. The first tab when it does not exist.
  final String? initialTab;
  const BusinessScreen({super.key, this.initialTab});

  @override
  State<BusinessScreen> createState() => _BusinessScreenState();
}

class _BusinessScreenState extends State<BusinessScreen> {
  Map<String, dynamic>? _catalog;
  String? _error;
  bool _loading = true;
  String? _tab;
  BizView _view = const BizView();

  @override
  void initState() {
    super.initState();
    _tab = widget.initialTab;
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  List<Map<String, dynamic>> get _tabs => [for (final t in (_catalog?['tabs'] as List? ?? const [])) if (t is Map) t.cast<String, dynamic>()];

  Future<void> _load() async {
    setState(() {
      _loading = _catalog == null;
      _error = null;
    });
    final res = await BusinessApi.catalog(context);
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (!res.success) {
        _error = businessError(res);
        return;
      }
      _catalog = res.data;
      final keys = _tabs.map((t) => '${t['key']}').toList();
      if (_tab == null || !keys.contains(_tab)) _tab = keys.isEmpty ? null : keys.first;
      // Keep a chosen currency only while the connector still lists it.
      final ids = [for (final c in (_catalog?['currencies'] as List? ?? const [])) if (c is Map) (c['id'] as num).toInt()];
      if (_view.currency != null && !ids.contains(_view.currency)) _view = BizView(mode: _view.mode, period: _view.period);
    });
  }

  String _asOf() {
    final raw = '${_catalog?['as_of'] ?? ''}';
    final m = RegExp(r'^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})').firstMatch(raw);
    final run = (_catalog?['run'] as Map?) ?? const {};
    final state = '${run['state']}';
    final when = m == null ? '' : 'As of ${bizXLabel(m.group(1)!)} ${m.group(2)}';
    final status = switch (state) {
      'running' => 'Updating${(run['percent'] as num?) == null ? '' : ' ${run['percent']}%'}',
      'never' => 'Not run yet',
      _ => '',
    };
    return [when, status].where((s) => s.isNotEmpty).join(' · ');
  }

  String _viewSummary() {
    final modes = {for (final v in (_catalog?['views'] as List? ?? const [])) if (v is Map) '${v['key']}': '${v['label']}'};
    final cur = [for (final c in (_catalog?['currencies'] as List? ?? const [])) if (c is Map) c];
    final chosen = cur.where((c) => _view.currency != null ? c['id'] == _view.currency : c['default'] == true).firstOrNull;
    return [modes[_view.mode] ?? _view.mode, if (chosen != null) '${chosen['code']}', '${_view.period} days'].join(', ');
  }

  Future<void> _pickView() async {
    final picked = await showSdSheet<BizView>(context, builder: (_) => _ViewSheet(catalog: _catalog!, current: _view));
    if (picked != null && picked != _view && mounted) setState(() => _view = picked);
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final tabs = _tabs;
    final cat = _catalog;
    final ready = cat?['ready'] != false;
    final run = (cat?['run'] as Map?) ?? const {};
    Map<String, dynamic>? current;
    for (final t in tabs) {
      if ('${t['key']}' == _tab) current = t;
    }

    Widget body;
    if (_loading) {
      body = const SdLoadingList();
    } else if (_error != null) {
      body = SdMessage(icon: Icons.error_outline, title: 'Could not load', message: _error, actionLabel: 'Retry', onAction: _load, error: true);
    } else if (current == null) {
      body = RefreshIndicator(
        onRefresh: _load,
        child: ListView(physics: const AlwaysScrollableScrollPhysics(), padding: const EdgeInsets.all(16), children: [
          if (cat?['unlocked'] == false)
            const BizLocked(locked: {
              'title': 'Business reports',
              'text': 'See your income, what changed and where money leaks, in WHMCS and in this app.',
            })
          else
            const SdMessage(icon: Icons.hourglass_empty, title: 'No reports yet', message: 'WHMCS has not listed any report. Pull down to check again.'),
        ]),
      );
    } else {
      final header = ready ? null : BizCollecting(step: '${run['step'] ?? ''}', percent: (run['percent'] as num?)?.toInt() ?? 0);
      final key = '${current['key']}';
      final adminUrl = '${cat?['admin_url'] ?? ''}';
      body = current['kind'] == 'inbox'
          ? FindingsView(key: ValueKey('inbox-$key'), scope: '${current['scope'] ?? ''}', view: _view, adminUrl: adminUrl, onRefreshed: _load, header: header)
          : ReportView(key: ValueKey('report-$key'), reportKey: key, view: _view, adminUrl: adminUrl, onRefreshed: _load, header: header);
    }

    final asOf = cat == null ? '' : _asOf();
    return Scaffold(
      appBar: AppBar(
        title: const Text('Business'),
        actions: [
          if (cat != null)
            IconButton(
              tooltip: 'View: ${_viewSummary()}',
              icon: const Icon(Icons.tune_rounded),
              onPressed: _pickView,
            ),
        ],
      ),
      body: Column(children: [
        if (tabs.isNotEmpty)
          BizChips([
            for (final t in tabs)
              (
                label: '${t['title']}',
                selected: '${t['key']}' == _tab,
                onTap: () => setState(() => _tab = '${t['key']}'),
                count: t['kind'] == 'inbox' ? (t['count'] as num?)?.toInt() : null,
                locked: t['locked'] == true,
              ),
          ]),
        if (cat != null)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
            child: Row(children: [
              Expanded(child: Text(asOf.isEmpty ? _viewSummary() : '$asOf · ${_viewSummary()}', style: context.tt.bodySmall!.copyWith(color: c.mute, fontFeatures: SdText.tabular))),
            ]),
          ),
        Expanded(child: body),
      ]),
    );
  }
}

class _ViewSheet extends StatefulWidget {
  final Map<String, dynamic> catalog;
  final BizView current;
  const _ViewSheet({required this.catalog, required this.current});

  @override
  State<_ViewSheet> createState() => _ViewSheetState();
}

class _ViewSheetState extends State<_ViewSheet> {
  late BizView _v = widget.current;

  Widget _group(String title, List<({String label, bool on, VoidCallback tap})> opts, {String? hint}) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.only(bottom: 16),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(title, style: context.tt.labelMedium!.copyWith(color: c.mute, fontWeight: FontWeight.w700)),
        const SizedBox(height: 8),
        Wrap(spacing: 8, runSpacing: 8, children: [
          for (final o in opts)
            Semantics(
              button: true,
              selected: o.on,
              child: InkWell(
                borderRadius: BorderRadius.circular(24),
                onTap: o.tap,
                child: Container(
                  constraints: const BoxConstraints(minHeight: 48, minWidth: 64),
                  padding: const EdgeInsets.symmetric(horizontal: 16),
                  decoration: BoxDecoration(
                    color: o.on ? c.peach : Colors.transparent,
                    border: Border.all(color: o.on ? c.rust : c.line2),
                    borderRadius: BorderRadius.circular(24),
                  ),
                  child: Center(widthFactor: 1, child: Text(o.label, style: context.tt.labelLarge!.copyWith(color: o.on ? c.rust : c.fg, fontWeight: FontWeight.w600))),
                ),
              ),
            ),
        ]),
        if (hint != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(hint, style: context.tt.bodySmall!.copyWith(color: c.mute))),
      ]),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final views = [for (final v in (widget.catalog['views'] as List? ?? const [])) if (v is Map) v];
    final currencies = [for (final v in (widget.catalog['currencies'] as List? ?? const [])) if (v is Map) v];
    final periods = [for (final p in (widget.catalog['periods'] as List? ?? const [30, 90, 365])) (p as num).toInt()];
    final defaultCur = currencies.where((x) => x['default'] == true).firstOrNull;
    final selectedCur = _v.currency ?? (defaultCur == null ? null : (defaultCur['id'] as num).toInt());
    return Padding(
      padding: const EdgeInsets.fromLTRB(20, 4, 20, 20),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('View', style: context.tt.titleMedium!.copyWith(color: c.fg, fontWeight: FontWeight.w700)),
        const SizedBox(height: 12),
        if (views.isNotEmpty)
          _group('Exchange rates', [
            for (final v in views) (label: '${v['label']}', on: _v.mode == '${v['key']}', tap: () => setState(() => _v = _v.copyWith(mode: '${v['key']}'))),
          ], hint: 'Actual: each amount at its own day\'s rate. Fixed: today\'s rate for every period. Per currency: no conversion.'),
        if (currencies.length > 1)
          _group('Currency', [
            for (final cur in currencies)
              (label: '${cur['code']}', on: selectedCur == (cur['id'] as num).toInt(), tap: () => setState(() => _v = _v.copyWith(currency: (cur['id'] as num).toInt()))),
          ]),
        _group('Period', [for (final p in periods) (label: '$p days', on: _v.period == p, tap: () => setState(() => _v = _v.copyWith(period: p)))]),
        FilledButton(onPressed: () => Navigator.of(context).pop(_v), child: const Text('Apply')),
      ]),
    );
  }
}
