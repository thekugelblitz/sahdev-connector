import 'package:material_ui/material_ui.dart';

import 'billing/invoice_payment_screen.dart';
import 'business/business_screen.dart';
import 'dashboard/dashboard_screen.dart';
import 'domains/domain_detail_screen.dart';
import 'domains/domains_screen.dart';
import 'domain_watch/domain_watch_screen.dart';
import 'fix_chat/changes_screen.dart';
import 'fix_chat/fix_chat_screen.dart';
import 'incidents/incidents_entry.dart';
import 'mcp/mcp_actions_screen.dart';
import 'mcp/mcp_screen.dart';
import 'orders/order_detail_screen.dart';
import 'orders/orders_screen.dart';
import 'search/search_screen.dart';
import 'services/service_actions_screen.dart';
import 'services/service_edit_screen.dart';
import 'tools/tools_screen.dart';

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
  // Sahdev looks inside a customer's hosting account and proposes fixes; every change is stored in WHMCS
  // with the admin's name. The connector checks the Sahdev ops-execute permission on each write.
  FeatureEntry(id: 'fix_chat', title: 'Fix chat', icon: Icons.build_circle_outlined, builder: (_) => const FixChatScreen()),
  FeatureEntry(id: 'changes', title: 'Changes', icon: Icons.history, builder: (_) => const ChangesScreen()),
  // 2.2.35: which WHMCS servers Sahdev AI may work in through MCP connectors (connector 6.9.88+), and the changes
  // it made there, with Undo. The connector checks the Site fixes right on each call.
  FeatureEntry(id: 'mcp', title: 'MCP connectors', icon: Icons.electrical_services_outlined, builder: (_) => const McpScreen()),
  FeatureEntry(id: 'ai_changes', title: 'AI changes', icon: Icons.auto_fix_high_outlined, builder: (_) => const McpActionsScreen()),
  incidentsFeatureEntry, // the Incident Center on the phone (incidents/incidents_entry.dart)
  // Paid domains not yet right at the registrar; needs Incident access in Sahdev as well.
  FeatureEntry(
    id: 'domain_watch',
    title: 'Domain watch',
    icon: Icons.domain_verification_outlined,
    builder: (_) => const DomainWatchScreen(),
    permission: 'List Domains',
  ),
  // Business reports (connector 6.10.30+): income, what changed, money to act on. The connector checks "View Business reports".
  FeatureEntry(
    id: 'business',
    title: 'Business',
    icon: Icons.insights_outlined,
    builder: (_) => const BusinessScreen(),
    permission: 'View Business reports',
  ),
  // Sahdev Cloud's free checks (DNS, SSL, mail security, ping...): no WHMCS permission, Sahdev Cloud's public limits.
  FeatureEntry(id: 'tools', title: 'Tools', icon: Icons.handyman_outlined, builder: (_) => const ToolsScreen()),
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
