import 'package:material_ui/material_ui.dart';

import '../feature_registry.dart';
import 'incident_detail_screen.dart';
import 'incidents_screen.dart';

/// Wiring for the app shell (left to the redesign work, which owns the shell and the notification router):
///
/// 1. Menu: add [incidentsFeatureEntry] to `featureEntries` in feature_registry.dart.
/// 2. Push tap: when a notification's data has `event_type: 'incident'`, push [incidentScreenForPush](data).
///    The connector sends `kind` (opened, warning, help, reminder, update, recovered), `incident_id`
///    (empty for warnings), `server_id`, `alert_id` and `link`, on the `sahdev_system_channel` channel.
final FeatureEntry incidentsFeatureEntry = FeatureEntry(
  id: 'incidents',
  title: 'Incidents',
  icon: Icons.report_gmailerrorred_outlined,
  // Needs Sahdev's Incident access (not a WHMCS role permission); the connector answers with a message without it.
  builder: (_) => const IncidentsScreen(),
);

/// The screen a tapped incident push opens: the incident, or the list (warnings have no incident yet).
Widget incidentScreenForPush(Map<String, dynamic> data) {
  final id = int.tryParse('${data['incident_id'] ?? ''}');
  return id != null && id > 0 ? IncidentDetailScreen(incidentId: id) : const IncidentsScreen();
}
