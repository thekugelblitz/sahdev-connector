import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

class ServiceActionsApi {
  /// The service, the module commands open to this admin, and the packages it can move to.
  static Future<OpsResult> info(BuildContext context, int serviceId) =>
      OpsClient.call(context, 'mobile_service_info', params: {'service_id': '$serviceId'});

  /// Saves WHMCS service fields (UpdateClientProduct): only the keys in [fields] change.
  static Future<OpsResult> edit(BuildContext context, int serviceId, Map<String, String> fields) =>
      OpsClient.call(context, 'mobile_service_edit', post: true, params: {'service_id': '$serviceId', ...fields});

  /// [op] is create, suspend, unsuspend, terminate, changepw or changepackage.
  static Future<OpsResult> run(BuildContext context, int serviceId, String op, {Map<String, String> extra = const {}}) =>
      OpsClient.call(context, 'mobile_service_command', post: true, params: {'service_id': '$serviceId', 'op': op, ...extra});
}
