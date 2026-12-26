import 'package:material_ui/material_ui.dart';

import '../../services/notification_router.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';
import '../../ui/sd_ui.dart';

/// Last week's five biggest ticket topics, so the cause gets fixed once. Needs Sahdev 6.9.75.
class TopProblemsScreen extends StatefulWidget {
  const TopProblemsScreen({super.key});

  @override
  State<TopProblemsScreen> createState() => _TopProblemsScreenState();
}

class _TopProblemsScreenState extends State<TopProblemsScreen> {
  Map<String, dynamic>? _data;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await OpsClient.call(context, 'mobile_top_problems');
    if (!mounted) return;
    setState(() {
      if (res.success && res.data?['problems'] is List) {
        _data = res.data;
        _error = null;
      } else {
        _error = res.success ? 'Update Sahdev on WHMCS to 6.9.75 or newer to see this.' : (res.message ?? 'Could not load the report.');
      }
    });
  }

  /// "+3 since the week before", "same as the week before", "-2 since the week before".
  static String trend(int now, int before) {
    final d = now - before;
    if (d == 0) return 'same as the week before';
    return '${d > 0 ? '+' : ''}$d since the week before';
  }

  @override
  Widget build(BuildContext context) {
    final d = _data;
    final tt = Theme.of(context).textTheme;
    final problems = ((d?['problems'] as List?) ?? const []).whereType<Map>().map((p) => p.cast<String, dynamic>()).toList();
    return Scaffold(
      appBar: AppBar(title: const Text('Top problems last week')),
      body: d == null
          ? (_error != null
              ? OpsMessage(_error!, icon: Icons.bar_chart_rounded, onRetry: _load)
              : const SdLoadingList())
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(padding: const EdgeInsets.all(16), children: [
                Text('${d['tickets'] ?? 0} new tickets, ${d['from']} to ${d['to']}.', style: tt.bodyMedium),
                const SizedBox(height: 12),
                if (problems.isEmpty) const Text('No new tickets last week.'),
                for (final p in problems)
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(16),
                      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        Row(children: [
                          Expanded(child: Text('${p['topic']}', style: tt.titleMedium)),
                          StatusPill('${p['count']} tickets', tone: OpsTone.warn),
                        ]),
                        const SizedBox(height: 4),
                        Text(trend((p['count'] as num?)?.toInt() ?? 0, (p['last_week'] as num?)?.toInt() ?? 0), style: tt.bodySmall),
                        const SizedBox(height: 8),
                        Text(p['suggestion'] == 'incident'
                            ? 'Most are linked to an incident: likely a server or product issue.'
                            : 'A knowledge-base article could answer these before they become tickets.'),
                        Wrap(spacing: 8, children: [
                          for (final id in ((p['examples'] as List?) ?? const []))
                            TextButton(
                              onPressed: () => NotificationRouter.onNotificationOpened({'type': 'ticket', 'ticket_id': '$id'}),
                              child: Text('#$id'),
                            ),
                        ]),
                      ]),
                    ),
                  ),
              ]),
            ),
    );
  }
}
