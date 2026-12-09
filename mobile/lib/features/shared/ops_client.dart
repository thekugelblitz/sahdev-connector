import 'package:flutter/widgets.dart';
import 'package:provider/provider.dart';

import '../../providers/auth_provider.dart';
import '../../services/api_service.dart';

typedef OpsResult = ApiResponse<Map<String, dynamic>>;
typedef OpsTransport = Future<OpsResult> Function(String action, Map<String, String> params, bool post);

/// How feature screens reach the connector's mobile_* actions, as the paired admin.
class OpsClient {
  /// Tests answer here instead of a WHMCS server.
  static OpsTransport? override;

  static final ApiService _api = ApiService();

  static Future<OpsResult> call(
    BuildContext context,
    String action, {
    Map<String, String> params = const {},
    bool post = false,
    Duration? timeout,
  }) {
    final transport = override;
    if (transport != null) return transport(action, params, post);
    final auth = context.read<AuthProvider>();
    final baseUrl = auth.baseUrl;
    final token = auth.token;
    if (baseUrl == null || token == null) {
      return Future.value(ApiResponse(success: false, message: 'This phone is not paired with WHMCS.'));
    }
    return _api.request(baseUrl: baseUrl, token: token, action: action, params: params, post: post, timeout: timeout);
  }
}
