import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_ui.dart';
import 'alerts_screen.dart';
import 'incident_detail_screen.dart';
import 'incident_settings_tab.dart';
import 'incidents_api.dart';
import 'incidents_ui.dart';
import 'servers_tab.dart';
import 'status_page_tab.dart';
import 'status_store.dart';

/// Incidents in four tabs: what needs you now, the servers Sahdev watches, the status page customers see, and
/// the settings behind them.
class IncidentsScreen extends StatefulWidget {
  /// 0 Overview, 1 Servers, 2 Status page, 3 Settings.
  final int initialTab;
  const IncidentsScreen({super.key, this.initialTab = 0});

  @override
  State<IncidentsScreen> createState() => _IncidentsScreenState();
}

class _IncidentsScreenState extends State<IncidentsScreen> {
  Map<String, dynamic>? _data;
  String? _error;
  bool _loading = false;
  final _status = StatusStore();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _status.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    final res = await IncidentsApi.summary(context);
    if (!mounted) return;
    setState(() {
      _loading = false;
      _error = res.success ? null : (res.message ?? 'Could not load incidents.');
      if (res.success) _data = res.data;
    });
  }

  List<Map<String, dynamic>> _list(String key) => ((_data?[key] as List?) ?? const []).cast<Map<String, dynamic>>();

  Future<void> _open(int id) async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => IncidentDetailScreen(incidentId: id)));
    if (mounted) _load();
  }

  Future<void> _join(Map<String, dynamic> i) async {
    final ok = await confirmChange(
      context,
      title: "You're on ${i['number']}?",
      message: 'You become the lead and it shows as Being handled. Everyone else with Incident access is told you are on it.',
      confirmLabel: "I'm on it",
    );
    if (!ok || !mounted) return;
    final res = await IncidentsApi.act(context, i['id'] as int, 'join');
    if (!mounted) return;
    showOpsSnack(context, res.success ? (res.data?['message'] as String? ?? 'You are on it.') : (res.message ?? 'Could not join.'));
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final counts = (_data?['counts'] as Map?)?.cast<String, dynamic>() ?? const {};
    final unseen = (counts['alerts'] as num?)?.toInt() ?? 0;
    return DefaultTabController(
      length: 4,
      initialIndex: widget.initialTab.clamp(0, 3),
      child: Scaffold(
        appBar: AppBar(
          title: const Text('Incidents'),
          actions: [
            IconButton(
              key: const Key('incidents-alerts'),
              tooltip: unseen > 0 ? '$unseen new alerts' : 'Alerts',
              icon: Badge(isLabelVisible: unseen > 0, label: Text('$unseen'), child: const Icon(Icons.notifications_outlined)),
              onPressed: () async {
                await Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AlertsScreen()));
                if (mounted) _load();
              },
            ),
          ],
          bottom: const TabBar(
            isScrollable: true,
            tabAlignment: TabAlignment.start,
            tabs: [
              Tab(key: Key('incidents-tab-overview'), text: 'Overview'),
              Tab(key: Key('incidents-tab-servers'), text: 'Servers'),
              Tab(key: Key('incidents-tab-status'), text: 'Status page'),
              Tab(key: Key('incidents-tab-settings'), text: 'Settings'),
            ],
          ),
        ),
        body: TabBarView(children: [
          _KeepAlive(child: RefreshIndicator(onRefresh: _load, child: _body(counts))),
          const ServersTab(),
          StatusPageTab(store: _status, openIncident: _open),
          IncidentSettingsTab(store: _status),
        ]),
      ),
    );
  }

  Widget _fill(Widget child) => LayoutBuilder(
        builder: (_, box) => SingleChildScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          child: ConstrainedBox(constraints: BoxConstraints(minHeight: box.maxHeight), child: child),
        ),
      );

  Widget _body(Map<String, dynamic> counts) {
    if (_error != null && _data == null) {
      return _fill(SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'Incidents did not load', message: _error, actionLabel: 'Try again', onAction: _load));
    }
    if (_data == null) {
      return const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList());
    }
    final c = context.sd;
    final needs = _list('needs_you');
    final others = _list('incidents').where((i) => i['needs_you'] != true).toList();
    final warnings = _list('warnings');
    int n(String k) => (counts[k] as num?)?.toInt() ?? 0;
    Widget row(Map<String, dynamic> i) => IncidentRow(
          key: Key('incident-${i['id']}'),
          incident: i,
          onOpen: () => _open(i['id'] as int),
          onJoin: i['can_join'] == true ? () => _join(i) : null,
        );
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
      children: [
        SdStatStrip([
          SdStat('${n('needs_you')}', 'Need you', valueColor: n('needs_you') > 0 ? c.bad : null),
          SdStat('${n('open')}', 'Open', valueColor: n('open') > 0 ? c.bad : null),
          SdStat('${n('warnings')}', 'Warnings', valueColor: n('warnings') > 0 ? c.warn : null),
        ]),
        if (_loading) const LinearProgressIndicator(minHeight: 2),
        if (needs.isEmpty && others.isEmpty && warnings.isEmpty && n('unwatched') > 0)
          Padding(
            padding: const EdgeInsets.only(top: 32),
            child: SdMessage(
              icon: Icons.visibility_off_outlined,
              title: '${n('unwatched')} server${n('unwatched') == 1 ? '' : 's'} not watched',
              message: 'No open incidents and no warnings, but a problem there raises no alert. Open Servers to see why.',
            ),
          )
        else if (needs.isEmpty && others.isEmpty && warnings.isEmpty)
          const Padding(
            padding: EdgeInsets.only(top: 32),
            child: SdMessage(icon: Icons.verified_user_outlined, title: 'All clear', message: 'No open incidents and no warnings.'),
          ),
        if (needs.isNotEmpty) ...[
          const SdSectionTitle('Needs you'),
          SdPanel(children: [for (final i in needs) row(i)]),
        ],
        if (others.isNotEmpty) ...[
          SdSectionTitle(needs.isEmpty ? 'Incidents' : 'Other incidents'),
          SdPanel(children: [for (final i in others) row(i)]),
        ],
        if (warnings.isNotEmpty) ...[
          const SdSectionTitle('Warnings'),
          SdPanel(children: [for (final w in warnings) WarningRow(warning: w)]),
        ],
      ],
    );
  }
}

/// Keeps a tab's scroll place when the staff member looks at another tab.
class _KeepAlive extends StatefulWidget {
  final Widget child;
  const _KeepAlive({required this.child});

  @override
  State<_KeepAlive> createState() => _KeepAliveState();
}

class _KeepAliveState extends State<_KeepAlive> with AutomaticKeepAliveClientMixin {
  @override
  bool get wantKeepAlive => true;

  @override
  Widget build(BuildContext context) {
    super.build(context);
    return widget.child;
  }
}
