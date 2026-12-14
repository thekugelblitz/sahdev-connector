import 'dart:convert';

import 'package:material_ui/material_ui.dart';

import '../shared/ops_client.dart';

/// The connector's mobile_copilot_* actions (lib/MobileCopilot.php): the same Copilot as the
/// WHMCS admin area, its conversations, confirmed operations and rollbacks.
class CopilotApi {
  static const _slow = Duration(seconds: 150);

  static Future<OpsResult> sessions(BuildContext context) => OpsClient.call(context, 'mobile_copilot_sessions');

  static Future<OpsResult> history(BuildContext context, String uuid) =>
      OpsClient.call(context, 'mobile_copilot_history', params: {'session_uuid': uuid});

  static Future<OpsResult> send(BuildContext context, String uuid, String message) => OpsClient.call(context, 'mobile_copilot_send',
      params: {'session_uuid': uuid, 'message': message, 'page_context': '{"source":"phone"}'}, post: true, timeout: _slow);

  static Future<OpsResult> delete(BuildContext context, String uuid) =>
      OpsClient.call(context, 'mobile_copilot_delete', params: {'session_uuid': uuid}, post: true);

  static Future<OpsResult> execute(BuildContext context, Map<String, dynamic> card, String password) =>
      OpsClient.call(context, 'mobile_copilot_execute', post: true, timeout: _slow, params: {
        'action_key': '${card['action_key'] ?? ''}',
        'params': jsonEncode(card['params'] ?? const {}),
        'proposal_id': '${card['proposal_id'] ?? ''}',
        'session_id': '${card['session_id'] ?? ''}',
        'admin_password': password,
      });

  static Future<OpsResult> rollback(BuildContext context, int journalId) =>
      OpsClient.call(context, 'mobile_copilot_rollback', params: {'journal_id': '$journalId'}, post: true, timeout: _slow);
}

/// What to show when Copilot refuses: an older connector does not know the mobile_copilot_* actions.
String copilotWhy(String? message, String fallback) =>
    (message ?? '').contains('Unknown mobile action') ? 'Update Sahdev on your WHMCS to 6.9.83 or later to use Copilot here.' : (message ?? fallback);
