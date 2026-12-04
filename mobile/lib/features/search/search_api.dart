import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

class SearchApi {
  /// Up to 5 hits per group: clients, tickets, invoices, domains, services, orders.
  static Future<OpsResult> find(BuildContext context, String query) =>
      OpsClient.call(context, 'mobile_search', params: {'q': query});
}
