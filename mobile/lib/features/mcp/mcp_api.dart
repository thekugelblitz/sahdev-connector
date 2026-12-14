import 'dart:convert';

import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

/// MCP connectors (connector 6.9.83, McpMobile): which WHMCS servers Sahdev AI may work in, and how, and
/// the changes it made there through MCP, kept in Sahdev Cloud for 48 hours with Undo. Needs the Site
/// fixes right; an older connector answers "Unsupported action".
class McpApi {
  static const _slow = Duration(seconds: 90);

  /// switches, switch_labels, token_hours, servers, roles, templates, always_blocked.
  static Future<OpsResult> settings(BuildContext context) => OpsClient.call(context, 'mobile_mcp_get');

  /// Saves the whole form; answers the same as [settings] plus `message`.
  static Future<OpsResult> save(BuildContext context, Map<String, dynamic> form) =>
      OpsClient.call(context, 'mobile_mcp_save', post: true, params: {'payload': jsonEncode(form)});

  /// actions (newest first), keep_hours.
  static Future<OpsResult> actions(BuildContext context) => OpsClient.call(context, 'mobile_mcp_actions', timeout: _slow);

  /// Undoes or makes again one change ([op] undo or redo); `message`.
  static Future<OpsResult> again(BuildContext context, Map<String, dynamic> action, String op) => OpsClient.call(context, 'mobile_mcp_action',
      post: true,
      timeout: _slow,
      params: {'id': '${action['id']}', 'op': op, 'service_id': '${action['service_id'] ?? 0}', 'cp_user': '${action['cp_user'] ?? ''}'});
}
