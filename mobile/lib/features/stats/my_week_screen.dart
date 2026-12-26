import 'package:material_ui/material_ui.dart';

import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';
import '../../ui/sd_ui.dart';

class MyWeekApi {
  /// The signed-in staff member's own weeks (newest first) and the team's time saved this month.
  /// WHMCS answers for the token's admin only. Needs Sahdev 6.9.75.
  static Future<OpsResult> load(BuildContext context) => OpsClient.call(context, 'mobile_my_stats');
}

/// "Your week": a private card for each of the last four weeks. No ranking, no other names.
class MyWeekScreen extends StatefulWidget {
  const MyWeekScreen({super.key});

  @override
  State<MyWeekScreen> createState() => _MyWeekScreenState();
}

class _MyWeekScreenState extends State<MyWeekScreen> {
  Map<String, dynamic>? _data;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await MyWeekApi.load(context);
    if (!mounted) return;
    setState(() {
      final weeks = res.data?['weeks'];
      if (res.success && weeks is List) {
        _data = res.data;
        _error = null;
      } else {
        // An older WHMCS does not know the action yet.
        _error = res.success ? 'Update Sahdev on WHMCS to 6.9.75 or newer to see your week.' : (res.message ?? 'Could not load your week.');
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    final weeks = ((data?['weeks'] as List?) ?? const []).whereType<Map>().map((w) => w.cast<String, dynamic>()).toList();
    final saved = (data?['time_saved'] as Map?)?.cast<String, dynamic>();
    return Scaffold(
      appBar: AppBar(title: const Text('Your week')),
      body: data == null
          ? (_error != null
              ? OpsMessage(_error!, icon: Icons.insights_outlined, onRetry: _load)
              : const SdLoadingList())
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(padding: const EdgeInsets.all(16), children: [
                for (final w in weeks) ...[WeekCard(w), const SizedBox(height: 12)],
                if (saved != null) _SavedCard(saved),
                const SizedBox(height: 8),
                Text('Only you can see these numbers.', style: Theme.of(context).textTheme.bodySmall),
              ]),
            ),
    );
  }
}

/// One week's card, in plain words. Lines with nothing to say are left out.
class WeekCard extends StatelessWidget {
  final Map<String, dynamic> w;
  const WeekCard(this.w, {super.key});

  static int? _n(Map<String, dynamic> w, String k) => (w[k] as num?)?.toInt();

  /// 75 -> "1 h 15 min", 9 -> "9 min".
  static String duration(int minutes) {
    if (minutes < 60) return '$minutes min';
    final h = minutes ~/ 60, m = minutes % 60;
    if (h >= 48) return '${(minutes / 1440).round()} days';
    return m == 0 ? '$h h' : '$h h $m min';
  }

  /// The card's lines, kept apart from the widget so tests can read them.
  static List<String> lines(Map<String, dynamic> w) {
    final out = <String>[];
    final solved = _n(w, 'solved') ?? 0, replies = _n(w, 'replies') ?? 0, tickets = _n(w, 'tickets') ?? 0;
    if (replies == 0) return ['A quiet week. Nothing to count yet.'];
    out.add('You sent $replies ${replies == 1 ? 'reply' : 'replies'} on $tickets ${tickets == 1 ? 'ticket' : 'tickets'}.');
    if (solved > 0) out.add('$solved ${solved == 1 ? 'ticket' : 'tickets'} solved.');
    final first = _n(w, 'avg_first_reply_min');
    if (first != null) out.add('Customers waited ${duration(first)} on average for your first reply.');
    final fastest = _n(w, 'fastest_fix_min');
    if (fastest != null) out.add('Your fastest fix took ${duration(fastest)}.');
    final thanks = _n(w, 'thanks') ?? 0;
    if (thanks > 0) out.add('Customers thanked you $thanks ${thanks == 1 ? 'time' : 'times'}.');
    final lateReplies = _n(w, 'late_replies') ?? 0, lateAlerts = _n(w, 'late_alerts') ?? 0;
    if (lateReplies + lateAlerts > 0) {
      final parts = [
        if (lateReplies > 0) '$lateReplies late-night ${lateReplies == 1 ? 'reply' : 'replies'}',
        if (lateAlerts > 0) '$lateAlerts late-night ${lateAlerts == 1 ? 'alert' : 'alerts'}',
      ];
      out.add('${parts.join(' and ')} between 22:00 and 07:00. Take it easy where you can.');
    }
    return out;
  }

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    final title = w['current'] == true ? 'This week so far' : 'Week of ${w['from'] ?? ''}';
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Expanded(child: Text(title, style: tt.titleMedium)),
            if ((_n(w, 'solved') ?? 0) > 0) StatusPill('${_n(w, 'solved')} solved', tone: OpsTone.ok),
          ]),
          const SizedBox(height: 8),
          for (final l in lines(w)) Padding(padding: const EdgeInsets.only(top: 4), child: Text(l, style: tt.bodyMedium)),
        ]),
      ),
    );
  }
}

class _SavedCard extends StatelessWidget {
  final Map<String, dynamic> s;
  const _SavedCard(this.s);

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    final minutes = (s['minutes'] as num?)?.toInt() ?? 0;
    return Card(
      child: ListTile(
        leading: const Icon(Icons.timer_outlined),
        title: Text(minutes == 0 ? 'Time saved by Sahdev this month' : 'Sahdev saved your team ${WeekCard.duration(minutes)} this month'),
        subtitle: Text('Autopilot replies and drafts, checks and fixes. A careful estimate.', style: tt.bodySmall),
      ),
    );
  }
}
