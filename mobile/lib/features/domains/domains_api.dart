import 'package:flutter/widgets.dart';

import '../shared/ops_client.dart';

class DomainsApi {
  static Future<OpsResult> list(BuildContext context, String status, String search, int page) =>
      OpsClient.call(context, 'mobile_domains', params: {'status': status, 'search': search, 'page': '$page'});

  static Future<OpsResult> detail(BuildContext context, int domainId) =>
      OpsClient.call(context, 'mobile_domain_detail', params: {'domain_id': '$domainId'});

  /// [op] is lock, unlock, renew or epp.
  static Future<OpsResult> act(BuildContext context, int domainId, String op) =>
      OpsClient.call(context, 'mobile_domain_action', post: true, params: {'domain_id': '$domainId', 'op': op});

  static Future<OpsResult> setNameservers(BuildContext context, int domainId, List<String> nameservers) =>
      OpsClient.call(context, 'mobile_domain_action',
          post: true, params: {'domain_id': '$domainId', 'op': 'nameservers', 'nameservers': nameservers.join('\n')});
}
