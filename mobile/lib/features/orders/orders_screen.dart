import 'package:material_ui/material_ui.dart';

import '../shared/ops_ui.dart';
import 'order_detail_screen.dart';
import 'orders_api.dart';

/// Orders, pending first: tap one to accept, cancel or mark it as fraud.
class OrdersScreen extends StatelessWidget {
  const OrdersScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return OpsPagedList(
      title: 'Orders',
      listKey: 'orders',
      initialFilter: 'pending',
      searchHint: 'Order #, client name or email',
      filters: const [('pending', 'Pending'), ('active', 'Active'), ('fraud', 'Fraud'), ('cancelled', 'Cancelled'), ('all', 'All')],
      load: OrdersApi.list,
      itemBuilder: (context, o, refresh) => ListTile(
        title: Row(children: [
          Text('#${o['id']}', style: mono(context, Theme.of(context).textTheme.titleSmall)),
          const SizedBox(width: 8),
          Expanded(child: Text('${o['client_name']}', overflow: TextOverflow.ellipsis)),
        ]),
        subtitle: Text('${o['date']} · ${o['payment_method']}'),
        trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
          Text('${o['amount_display']}', style: mono(context)),
          const SizedBox(height: 4),
          StatusPill('${o['status']}'),
        ]),
        onTap: () async {
          final changed = await Navigator.of(context).push<bool>(
            MaterialPageRoute(builder: (_) => OrderDetailScreen(orderId: o['id'] as int)),
          );
          if (changed == true) refresh();
        },
      ),
    );
  }
}
