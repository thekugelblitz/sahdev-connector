import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

class OrdersApi {
  static Future<OpsResult> list(BuildContext context, String status, String search, int page) =>
      OpsClient.call(context, 'mobile_orders', params: {'status': status, 'search': search, 'page': '$page'});

  static Future<OpsResult> detail(BuildContext context, int orderId) =>
      OpsClient.call(context, 'mobile_order_detail', params: {'order_id': '$orderId'});

  /// [op] is accept, cancel, fraud or pending. On accept, [picks] holds WHMCS's order-page
  /// choices: `server_<serviceId>` and `registrar_<domainId>`.
  static Future<OpsResult> act(BuildContext context, int orderId, String op,
          {bool? sendEmail, bool? autosetup, bool? sendRegistrar, Map<String, String> picks = const {}}) =>
      OpsClient.call(context, 'mobile_order_action', post: true, params: {
        'order_id': '$orderId',
        'op': op,
        if (sendEmail != null) 'send_email': sendEmail ? '1' : '0',
        if (autosetup != null) 'autosetup': autosetup ? '1' : '0',
        if (sendRegistrar != null) 'send_registrar': sendRegistrar ? '1' : '0',
        ...picks,
      });
}
