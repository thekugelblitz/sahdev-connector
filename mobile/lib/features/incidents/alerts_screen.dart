import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_ui.dart';
import 'incident_detail_screen.dart';
import 'incidents_api.dart';

/// This admin's incident alerts (new incident, warning, asked to help, reminder, recovered), newest first.
/// The same list feeds the phone push and the WHMCS browser alerts; seeing one anywhere marks it seen.
class AlertsScreen extends StatefulWidget {
  const AlertsScreen({super.key});

  @override
  State<AlertsScreen> createState() => _AlertsScreenState();
}

class _AlertsScreenState extends State<AlertsScreen> {
  List<Map<String, dynamic>>? _alerts;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await IncidentsApi.alerts(context);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load alerts.');
      if (res.success) _alerts = ((res.data!['alerts'] as List?) ?? const []).cast<Map<String, dynamic>>();
    });
  }

  Future<void> _open(Map<String, dynamic> a) async {
    if (a['seen'] != true) IncidentsApi.markSeen(context, [a['id'] as int]);
    final id = (a['incident_id'] as num?)?.toInt();
    if (id != null) {
      await Navigator.of(context).push(MaterialPageRoute(builder: (_) => IncidentDetailScreen(incidentId: id)));
    }
    if (mounted) _load();
  }

  Future<void> _seenAll() async {
    final res = await IncidentsApi.markSeen(context);
    if (!mounted) return;
    showOpsSnack(context, res.success ? 'All alerts marked as seen' : (res.message ?? 'That did not work.'));
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final any = (_alerts ?? const []).any((a) => a['seen'] != true);
    return Scaffold(
      appBar: AppBar(title: const Text('Alerts'), actions: [
        if (any) TextButton(key: const Key('alerts-seen-all'), onPressed: _seenAll, child: const Text('Mark all seen')),
      ]),
      body: RefreshIndicator(onRefresh: _load, child: _body()),
    );
  }

  Widget _body() {
    final list = _alerts;
    if (list == null) {
      return _error != null
          ? ListView(children: [SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'Alerts did not load', message: _error, actionLabel: 'Try again', onAction: _load)])
          : const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList());
    }
    if (list.isEmpty) {
      return ListView(children: const [SdMessage(icon: Icons.notifications_none, title: 'No alerts yet')]);
    }
    final c = context.sd;
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
      children: [
        SdPanel(children: [
          for (final a in list)
            SdRow(
              key: Key('alert-${a['id']}'),
              onTap: () => _open(a),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Padding(
                  padding: const EdgeInsets.only(top: 6, right: 10),
                  child: Container(width: 8, height: 8, decoration: BoxDecoration(color: a['seen'] == true ? Colors.transparent : c.bad, shape: BoxShape.circle)),
                ),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text('${a['title']}', style: context.tt.titleSmall!.copyWith(fontWeight: a['seen'] == true ? FontWeight.w500 : FontWeight.w700)),
                    if ('${a['body']}'.isNotEmpty) ...[const SizedBox(height: 2), Text('${a['body']}', style: context.tt.bodySmall)],
                    const SizedBox(height: 4),
                    Text('${a['age']} ago', style: context.tt.bodySmall!.copyWith(color: c.mute)),
                  ]),
                ),
              ]),
            ),
        ]),
      ],
    );
  }
}
