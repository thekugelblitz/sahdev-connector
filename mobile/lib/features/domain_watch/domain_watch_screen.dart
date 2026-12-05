import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_ui.dart';
import 'domain_watch_api.dart';
import 'domain_watch_detail_screen.dart';

const _statusOrder = ['investigate', 'false_positive', 'resolved'];

SdTone domainWatchTone(String status) => switch (status) {
      'investigate' => SdTone.bad,
      'resolved' => SdTone.ok,
      _ => SdTone.neutral,
    };

/// Domain renewal watch: domains a client paid for that are not right at the registrar yet.
class DomainWatchScreen extends StatefulWidget {
  const DomainWatchScreen({super.key});

  @override
  State<DomainWatchScreen> createState() => _DomainWatchScreenState();
}

class _DomainWatchScreenState extends State<DomainWatchScreen> {
  final _search = TextEditingController();
  String _status = 'investigate';
  Map<String, dynamic>? _data;
  String? _error;
  bool _loading = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    final res = await DomainWatchApi.list(context, status: _status, search: _search.text.trim());
    if (!mounted) return;
    setState(() {
      _loading = false;
      _error = res.success ? null : (res.message ?? 'Could not load the domain renewal watch.');
      if (res.success) _data = res.data;
    });
  }

  Future<void> _open(Map<String, dynamic> entry) async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => DomainWatchDetailScreen(entry: entry, meta: _data ?? const {})));
    if (mounted) _load();
  }

  @override
  Widget build(BuildContext context) {
    final counts = (_data?['counts'] as Map?)?.cast<String, dynamic>() ?? const {};
    final labels = (_data?['statuses'] as Map?)?.cast<String, dynamic>() ?? const {'investigate': 'Investigate', 'false_positive': 'False positive', 'resolved': 'Resolved'};
    final entries = ((_data?['entries'] as List?) ?? const []).cast<Map<String, dynamic>>();
    int n(String s) => (counts[s] as num?)?.toInt() ?? 0;
    void pick(String s) {
      setState(() => _status = s);
      _load();
    }

    return Scaffold(
      appBar: AppBar(title: const Text('Domain watch')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(physics: const AlwaysScrollableScrollPhysics(), children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
            child: Text('Paid for, but not yet registered or renewed at the registrar. Nothing changes until you choose.',
                style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
          ),
          SdFilterBar([
            for (final s in _statusOrder) SdFilter('${labels[s] ?? s}', count: n(s), selected: _status == s, onTap: () => pick(s)),
            SdFilter('All', count: _statusOrder.fold<int>(0, (a, s) => a + n(s)), selected: _status == 'all', onTap: () => pick('all')),
          ]),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
            child: SdSearchField(controller: _search, hint: 'Find a domain', onSubmitted: (_) => _load()),
          ),
          if (_loading && _data == null)
            const SdLoadingList()
          else if (_error != null)
            SdMessage(icon: Icons.error_outline, title: 'Could not load', message: _error, actionLabel: 'Try again', onAction: _load, error: true)
          else if (entries.isEmpty)
            SdMessage(
              icon: Icons.verified_outlined,
              title: _status == 'investigate' ? 'Nothing to look at' : 'No entries here',
              message: _status == 'investigate' ? 'Every paid domain checked so far is right at the registrar.' : null,
            )
          else
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
              child: SdPanel(divided: true, children: [for (final e in entries) _EntryRow(entry: e, onOpen: () => _open(e))]),
            ),
        ]),
      ),
    );
  }
}

class _EntryRow extends StatelessWidget {
  final Map<String, dynamic> entry;
  final VoidCallback onOpen;
  const _EntryRow({required this.entry, required this.onOpen});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final e = entry;
    final now = e['problem_now'] == true;
    return SdRow(
      onTap: onOpen,
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('${e['domain']}', style: SdText.mono(context, size: 15, color: c.fg)),
            const SizedBox(height: 2),
            Text('${e['reason_label']}', style: context.tt.bodySmall!.copyWith(color: c.mute)),
            const SizedBox(height: 2),
            Text('${e['client_name']} · ${e['kind']}', style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ]),
        ),
        const SizedBox(width: 8),
        Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
          SdPill('${e['status_label']}', tone: domainWatchTone('${e['status']}')),
          const SizedBox(height: 4),
          SdPill(now ? 'Still seen' : 'Looks right', tone: now ? SdTone.warn : SdTone.ok, dot: false),
        ]),
      ]),
    );
  }
}
