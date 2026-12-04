import 'package:material_ui/material_ui.dart';

import '../shared/ops_ui.dart';
import 'domain_detail_screen.dart';
import 'domains_api.dart';

/// Days left as a pill: red within a week or past, amber within 30 days.
StatusPill expiryPill(int? daysLeft) {
  if (daysLeft == null) return const StatusPill('No expiry', tone: OpsTone.neutral);
  if (daysLeft < 0) return const StatusPill('Expired', tone: OpsTone.bad);
  if (daysLeft <= 7) return StatusPill('${daysLeft}d left', tone: OpsTone.bad);
  if (daysLeft <= 30) return StatusPill('${daysLeft}d left', tone: OpsTone.warn);
  return StatusPill('${daysLeft}d left', tone: OpsTone.ok);
}

/// Domains, expiring soonest first: tap one for lock, nameservers, renewal and EPP code.
class DomainsScreen extends StatelessWidget {
  const DomainsScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return OpsPagedList(
      title: 'Domains',
      listKey: 'domains',
      initialFilter: 'expiring',
      searchHint: 'Domain name',
      filters: const [('expiring', 'Expiring in 30 days'), ('expired', 'Expired'), ('active', 'Active'), ('pending', 'Pending'), ('all', 'All')],
      load: DomainsApi.list,
      itemBuilder: (context, d, refresh) => ListTile(
        title: Text('${d['domain']}', style: mono(context, Theme.of(context).textTheme.titleSmall)),
        subtitle: Text('${d['client_name']} · expires ${d['expiry_date']}${d['auto_renew'] == true ? '' : ' · auto-renew off'}'),
        trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
          expiryPill((d['days_left'] as num?)?.toInt()),
          const SizedBox(height: 4),
          StatusPill('${d['status']}'),
        ]),
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => DomainDetailScreen(domainId: d['id'] as int))),
      ),
    );
  }
}
