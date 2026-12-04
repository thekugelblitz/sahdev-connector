import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

/// The connector's Incident Center (connector 6.6.0 or later). Staff need Incident access in their
/// WHMCS role; without it every call answers "Your role does not include Incident access."
class IncidentsApi {
  /// Needs you, open incidents, warnings and new alerts: `counts`, `needs_you`, `incidents`, `warnings`, `alerts`.
  static Future<OpsResult> summary(BuildContext context) => OpsClient.call(context, 'mobile_incidents');

  /// One incident: `incident`, `checks`, `people`, `tickets`, `timeline`, `staff`, `rule_options`, `actions`, `statuses`.
  static Future<OpsResult> detail(BuildContext context, int incidentId) =>
      OpsClient.call(context, 'mobile_incident_detail', params: {'incident_id': '$incidentId'});

  /// [op] is one of the incident's `actions`: join, leave, invite (admin_ids, message), note (text),
  /// confirm, dismiss, reopen, status (status, note), link / unlink (ticket), false_positive (reason, rule, threshold).
  /// Answers with the updated incident, like [detail].
  static Future<OpsResult> act(BuildContext context, int incidentId, String op, [Map<String, String> fields = const {}]) =>
      OpsClient.call(context, 'mobile_incident_action', post: true, params: {'incident_id': '$incidentId', 'op': op, ...fields});

  /// This admin's alerts, newest first, seen or not: `alerts`.
  static Future<OpsResult> alerts(BuildContext context) => OpsClient.call(context, 'mobile_alerts');

  /// Marks the given alerts as seen, or all of them when [ids] is empty.
  static Future<OpsResult> markSeen(BuildContext context, [List<int> ids = const []]) =>
      OpsClient.call(context, 'mobile_alerts', post: true, params: {'op': 'seen', 'ids': ids.join(',')});
}
