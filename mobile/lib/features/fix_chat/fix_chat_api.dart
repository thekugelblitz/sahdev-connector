import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

/// Fix chat and account changes (the connector's MobileOpsService). Staff type a site or a problem,
/// Sahdev looks inside the customer's hosting account and answers with fix cards. Every change is
/// stored in WHMCS with the admin's name. Writes need the Sahdev ops-execute permission.
class FixChatApi {
  /// Looking inside an account or changing it takes several calls to the server: longer than a list.
  static const _slow = Duration(seconds: 60);

  /// Starts a chat (no [chatUuid]) or adds to one. Answers `chat_uuid` and the new `messages`.
  static Future<OpsResult> send(BuildContext context, String text, {String? chatUuid}) => OpsClient.call(context, 'mobile_fix_chat_send',
      post: true, timeout: _slow, params: {'text': text, if (chatUuid != null) 'chat_uuid': chatUuid});

  /// Messages after [afterId]: `messages`.
  static Future<OpsResult> poll(BuildContext context, String chatUuid, int afterId) =>
      OpsClient.call(context, 'mobile_fix_chat_get', params: {'chat_uuid': chatUuid, 'after_id': '$afterId'});

  /// Applies fix [key]. Answers `message`, which holds a change card.
  static Future<OpsResult> apply(BuildContext context, String chatUuid, String key) =>
      OpsClient.call(context, 'mobile_fix_apply', post: true, timeout: _slow, params: {'chat_uuid': chatUuid, 'key': key});

  /// Offers fix [key] to the customer on [where]: a ticket number or a live chat link. Answers `message`.
  static Future<OpsResult> offer(BuildContext context, String chatUuid, String key, String where) =>
      OpsClient.call(context, 'mobile_fix_offer', post: true, params: {'chat_uuid': chatUuid, 'key': key, 'where': where});

  /// One page of changes: `entries`, `total`. [state] '' is every change.
  static Future<OpsResult> changes(BuildContext context, {String site = '', String state = '', int page = 1}) =>
      OpsClient.call(context, 'mobile_changes', params: {if (site.isNotEmpty) 'site': site, if (state.isNotEmpty) 'state': state, 'page': '$page'});

  /// Undoes change [opId]: `ok`, `message`, `entry`.
  static Future<OpsResult> undo(BuildContext context, String opId) =>
      OpsClient.call(context, 'mobile_change_undo', post: true, timeout: _slow, params: {'op_id': opId});
}
