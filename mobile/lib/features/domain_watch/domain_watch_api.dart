import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

/// The connector's domain renewal watch (connector 6.9.0 or later): paid domains that are not right at the
/// registrar yet. Staff need Incident access in Sahdev and "List Domains" in their WHMCS role. Both calls are POST.
class DomainWatchApi {
  /// [status] is investigate, false_positive, resolved or all. Answers `entries`, `counts`, `statuses`, `reasons`,
  /// `can_registrar`, `can_ticket`, `departments` and `scanned_at`.
  static Future<OpsResult> list(BuildContext context, {String status = 'investigate', String search = ''}) =>
      OpsClient.call(context, 'mobile_domain_watch', post: true, params: {'status': status, 'search': search});

  /// [op] is status (status, note), note (note), register, renew, sync, or ticket (deptid, subject, message).
  /// Answers with `message` and the updated `entry`.
  static Future<OpsResult> act(BuildContext context, int entryId, String op, [Map<String, String> fields = const {}]) =>
      OpsClient.call(context, 'mobile_domain_watch_action', post: true, params: {'entry_id': '$entryId', 'op': op, ...fields});
}
