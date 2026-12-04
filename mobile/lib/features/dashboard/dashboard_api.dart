import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

class DashboardApi {
  /// Counts and income the admin's WHMCS role may see; others come back null and are listed in `hidden`.
  static Future<OpsResult> load(BuildContext context) => OpsClient.call(context, 'mobile_dashboard');
}
