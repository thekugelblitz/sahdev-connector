import 'package:material_ui/material_ui.dart';

import '../../screens/invoices_screen.dart';
import '../../services/notification_router.dart';
import '../domains/domains_screen.dart';
import '../orders/orders_screen.dart';
import '../search/search_screen.dart';
import '../shared/ops_ui.dart';
import '../stats/my_week_screen.dart';
import '../stats/top_problems_screen.dart';
import '../../ui/sd_ui.dart';
import 'dashboard_api.dart';

/// Today at a glance: income, pending orders, tickets awaiting reply, overdue invoices,
/// domains expiring soon and who is online.
class DashboardScreen extends StatefulWidget {
  const DashboardScreen({super.key});

  @override
  State<DashboardScreen> createState() => _DashboardScreenState();
}

class _DashboardScreenState extends State<DashboardScreen> {
  Map<String, dynamic>? _data;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await DashboardApi.load(context);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load the dashboard.');
      if (res.success) _data = res.data;
    });
  }

  void _open(Widget screen) => Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));

  /// The Tickets tab (Awaiting Reply first, as WHMCS): back to the app shell, then switch tab.
  void _openTickets() {
    Navigator.of(context).popUntil((r) => r.isFirst);
    NotificationRouter.onSwitchTab?.call(1);
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Dashboard'),
        actions: [
          IconButton(tooltip: 'Search', icon: const Icon(Icons.search), onPressed: () => _open(const SearchScreen())),
        ],
      ),
      body: data == null
          ? (_error != null
              ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load)
              : const SdLoadingList())
          : RefreshIndicator(onRefresh: _load, child: _body(data)),
    );
  }

  Widget _body(Map<String, dynamic> d) {
    final hidden = ((d['hidden'] as List?) ?? const []).cast<String>();
    final income = d['income'] as Map<String, dynamic>?;
    int? count(String key) => (d[key] as num?)?.toInt();
    OpsTone attention(int? n, OpsTone tone) => (n ?? 0) > 0 ? tone : OpsTone.ok;

    final tiles = <Widget>[
      _Tile(
        label: 'Income today',
        value: income?['today_display'] as String?,
        hidden: hidden.contains('income'),
      ),
      _Tile(
        label: 'Income this month',
        value: income?['month_display'] as String?,
        hidden: hidden.contains('income'),
      ),
      _Tile(
        label: 'Pending orders',
        value: count('orders_pending')?.toString(),
        hidden: hidden.contains('orders_pending'),
        tone: attention(count('orders_pending'), OpsTone.warn),
        onTap: () => _open(const OrdersScreen()),
      ),
      _Tile(
        label: 'Tickets awaiting reply',
        value: count('tickets_awaiting')?.toString(),
        hidden: hidden.contains('tickets_awaiting'),
        tone: attention(count('tickets_awaiting'), OpsTone.warn),
        onTap: _openTickets,
      ),
      _Tile(
        label: 'Overdue invoices',
        value: count('invoices_overdue')?.toString(),
        hidden: hidden.contains('invoices_overdue'),
        tone: attention(count('invoices_overdue'), OpsTone.bad),
        onTap: () => _open(const InvoicesScreen(initialFilter: 'Overdue')),
      ),
      _Tile(
        label: 'Domains expiring in 30 days',
        value: count('domains_expiring')?.toString(),
        hidden: hidden.contains('domains_expiring'),
        tone: attention(count('domains_expiring'), OpsTone.warn),
        onTap: () => _open(const DomainsScreen()),
      ),
    ];

    final staff = ((d['staff_online'] as List?) ?? const []).cast<Map<String, dynamic>>();
    final tt = Theme.of(context).textTheme;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        LayoutBuilder(builder: (context, c) {
          final width = (c.maxWidth - 12) / 2;
          return Wrap(spacing: 12, runSpacing: 12, children: [for (final t in tiles) SizedBox(width: width, child: t)]);
        }),
        const SizedBox(height: 12),
        Card(
          child: ListTile(
            key: const Key('open-my-week'),
            leading: const Icon(Icons.insights_outlined),
            title: const Text('Your week'),
            subtitle: const Text('Your replies, fixes and thank-yous. Only you see it.'),
            trailing: const Icon(Icons.chevron_right_rounded),
            onTap: () => _open(const MyWeekScreen()),
          ),
        ),
        Card(
          child: ListTile(
            key: const Key('open-top-problems'),
            leading: const Icon(Icons.bar_chart_rounded),
            title: const Text('Top problems last week'),
            subtitle: const Text('What customers asked about most, and what to fix.'),
            trailing: const Icon(Icons.chevron_right_rounded),
            onTap: () => _open(const TopProblemsScreen()),
          ),
        ),
        const SizedBox(height: 24),
        Text('Staff online', style: tt.titleMedium),
        const SizedBox(height: 8),
        if (hidden.contains('staff_online'))
          const Text('Hidden by your WHMCS role.')
        else if (staff.isEmpty)
          const Text('Nobody is online right now.')
        else
          Card(
            child: Column(children: [
              for (final s in staff)
                ListTile(
                  leading: const Icon(Icons.person_outline),
                  title: Text('${s['name']}'),
                  trailing: Wrap(spacing: 6, children: [
                    if (s['web'] == true) const StatusPill('Web', tone: OpsTone.ok),
                    if (s['app'] == true) const StatusPill('App', tone: OpsTone.ok),
                  ]),
                ),
            ]),
          ),
        const SizedBox(height: 8),
        Text('Updated ${d['generated_at'] ?? ''}', style: tt.bodySmall),
      ],
    );
  }
}

class _Tile extends StatelessWidget {
  final String label;
  final String? value;
  final bool hidden;
  final OpsTone? tone;
  final VoidCallback? onTap;

  const _Tile({required this.label, required this.value, this.hidden = false, this.tone, this.onTap});

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    final cs = Theme.of(context).colorScheme;
    return Card(
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: hidden ? null : onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: tt.bodySmall?.copyWith(color: cs.onSurfaceVariant), maxLines: 2),
            const SizedBox(height: 8),
            // Long amounts (₹1,42,380.00) shrink to one line instead of wrapping.
            FittedBox(
              fit: BoxFit.scaleDown,
              alignment: Alignment.centerLeft,
              child: Text(hidden ? '—' : (value ?? '—'), maxLines: 1, style: mono(context, tt.headlineSmall)),
            ),
            const SizedBox(height: 6),
            if (hidden)
              Text('Hidden by your role', style: tt.labelSmall?.copyWith(color: cs.onSurfaceVariant))
            else if (tone != null)
              StatusPill(tone == OpsTone.ok ? 'All clear' : (tone == OpsTone.bad ? 'Overdue' : 'Needs attention'), tone: tone),
          ]),
        ),
      ),
    );
  }
}
