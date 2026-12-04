import 'package:material_ui/material_ui.dart';

import 'billing/invoice_payment_screen.dart';
import 'dashboard/dashboard_screen.dart';
import 'domains/domain_detail_screen.dart';
import 'domains/domains_screen.dart';
import 'incidents/incidents_entry.dart';
import 'orders/order_detail_screen.dart';
import 'orders/orders_screen.dart';
import 'search/search_screen.dart';
import 'services/service_actions_screen.dart';
import 'services/service_edit_screen.dart';

/// A screen for the app's "More" menu.
class FeatureEntry {
  final String id;
  final String title;
  final IconData icon;
  final WidgetBuilder builder;

  /// The WHMCS role permission the screen needs (null: each part checks its own).
  /// The connector enforces it; the menu may use it as a hint.
  final String? permission;

  const FeatureEntry({required this.id, required this.title, required this.icon, required this.builder, this.permission});
}

final List<FeatureEntry> featureEntries = [
  FeatureEntry(id: 'dashboard', title: 'Dashboard', icon: Icons.space_dashboard_outlined, builder: (_) => const DashboardScreen()),
  incidentsFeatureEntry, // the Incident Center on the phone (incidents/incidents_entry.dart)
  FeatureEntry(id: 'search', title: 'Search', icon: Icons.search, builder: (_) => const SearchScreen()),
  FeatureEntry(
    id: 'orders',
    title: 'Orders',
    icon: Icons.shopping_bag_outlined,
    builder: (_) => const OrdersScreen(),
    permission: 'View Orders',
  ),
  FeatureEntry(
    id: 'domains',
    title: 'Domains',
    icon: Icons.language,
    builder: (_) => const DomainsScreen(),
    permission: 'List Domains',
  ),
];

/// Screens for one record, for other parts of the app to open by ID
/// (e.g. "Take payment" from an invoice, "Server commands" from a service).
final Map<String, Widget Function(int id)> featureRecordScreens = {
  'order': (id) => OrderDetailScreen(orderId: id),
  'domain': (id) => DomainDetailScreen(domainId: id),
  'invoice_payment': (id) => InvoicePaymentScreen(invoiceId: id),
  'service_actions': (id) => ServiceActionsScreen(serviceId: id),
  'service_edit': (id) => ServiceEditScreen(serviceId: id),
};

/// Opens a client or ticket from a feature screen (search). The app shell sets this to its own
/// client and ticket screens; until then the ID is shown.
void Function(BuildContext context, String type, int id)? coreRecordOpener;

void openCoreRecord(BuildContext context, String type, int id) {
  final opener = coreRecordOpener;
  if (opener != null) {
    opener(context, type, id);
    return;
  }
  final label = type == 'tickets' ? 'Ticket' : 'Client';
  ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(content: Text('$label #$id: open it from the ${label}s tab.')));
}
