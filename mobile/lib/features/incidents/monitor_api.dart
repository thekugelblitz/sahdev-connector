import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

/// Servers and the Sahdev status page through the connector (connector 6.9.22, lib/MobileStatus.php). Staff need
/// Incident access; the status page's own settings and services also need Sahdev's Settings access (`can.page`).
class MonitorApi {
  /// Every active WHMCS server, problems first: `servers`, `tally`, `roles`, `cities`.
  static Future<OpsResult> servers(BuildContext context) => OpsClient.call(context, 'mobile_servers');

  /// [op] is watch (on), role (role), location (name, lat, lng), test or poll_all. Answers like [servers]
  /// with a `message`, or with `test` for Test now.
  static Future<OpsResult> server(BuildContext context, String op, {int? serverId, Map<String, String> fields = const {}}) =>
      OpsClient.call(context, 'mobile_server_action', post: true, params: {'op': op, if (serverId != null) 'server_id': '$serverId', ...fields});

  /// The status page as customers see it, with `connected`, `available`, `note`, `page`, `overall`, `components`,
  /// `items`, `announcements`, `subscribers`, `choices`, `settings`, `can` and `incidents` (key => incident id).
  static Future<OpsResult> statusPage(BuildContext context) => OpsClient.call(context, 'mobile_status_page');

  /// [op]: settings, page, component, item_add, item_edit, item_hide, item_update, update_edit, item_delete,
  /// ann_add, ann_edit, ann_hide, ann_delete. Answers like [statusPage] with a `message`.
  static Future<OpsResult> status(BuildContext context, String op, [Map<String, String> fields = const {}]) =>
      OpsClient.call(context, 'mobile_status_action', post: true, params: {'op': op, ...fields});

  /// True when the connector is older than 6.9.22 and does not know these calls.
  static bool tooOld(String? message) => (message ?? '').contains('Unknown mobile action');

  static const String tooOldText = 'Update Sahdev on your WHMCS to 6.9.22 or later to see this here.';
}

/// Words the status page uses, the same as Sahdev Cloud's.
const Map<String, String> statusWords = {
  'operational': 'Working',
  'degraded': 'Slow',
  'partial_outage': 'Partly down',
  'major_outage': 'Down',
  'maintenance': 'Maintenance',
  'stale': 'No recent data',
  'investigating': 'Investigating',
  'identified': 'Identified',
  'monitoring': 'Monitoring',
  'resolved': 'Resolved',
  'scheduled': 'Scheduled',
  'in_progress': 'In progress',
  'completed': 'Completed',
  'none': 'No impact',
  'minor': 'Minor',
  'major': 'Major',
  'critical': 'Critical',
};

String statusWord(Object? key) => statusWords['$key'] ?? '$key'.replaceAll('_', ' ');
