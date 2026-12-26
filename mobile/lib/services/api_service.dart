import 'dart:async';
import 'dart:convert';
import 'dart:io' show SocketException, TlsException;
import 'dart:typed_data';
import 'package:http/http.dart' as http;
import '../config/api_config.dart';
import '../utils/html_utils.dart';
import 'picture_draft.dart';

class ApiResponse<T> {
  final bool success;
  final T? data;
  final String? message;

  /// WHMCS could not be reached at all (no network, timeout): offline mode reads the saved copy and
  /// queues replies. False when WHMCS answered, even with an error.
  final bool unreachable;

  /// The connector's `error_code` on a refusal (for example `ticket_changed`), from [ApiService.request].
  final String? errorCode;

  ApiResponse({required this.success, this.data, this.message, this.unreachable = false, this.errorCode});

  factory ApiResponse.failed(Object e) =>
      ApiResponse(success: false, message: ApiService.networkError(e), unreachable: e is TimeoutException || e is SocketException || e is http.ClientException);
}

class ApiService {
  /// Tests pass a fake client; the app uses one real client per service.
  ApiService({http.Client? client}) : _client = client ?? http.Client();

  final http.Client _client;
  final Duration _timeout = const Duration(seconds: 15);

  /// Messages with pictures: a few megabytes over a phone connection.
  static const _uploadTimeout = Duration(seconds: 90);

  /// Cached working candidate endpoint index into ApiConfig.candidateEndpoints()
  static int? _workingCandidateIndex;

  /// Order in which to try the candidates: [module]'s endpoints first when given (a QR names the
  /// addon that issued it), else the endpoint that answered last, then the rest in default order.
  static List<int> candidateOrder(List<String> candidates, {String? module}) {
    final ordered = <int>[];
    void add(int i) {
      if (!ordered.contains(i)) ordered.add(i);
    }

    if (module != null && ApiConfig.modules.contains(module)) {
      for (int i = 0; i < candidates.length; i++) {
        if (ApiConfig.moduleOf(candidates[i]) == module) add(i);
      }
    } else if (_workingCandidateIndex != null && _workingCandidateIndex! < candidates.length) {
      add(_workingCandidateIndex!);
    }
    for (int i = 0; i < candidates.length; i++) {
      add(i);
    }
    return ordered;
  }

  /// Until an endpoint is known, a token refused by one addon (HTTP 401/403) may belong to the
  /// other one (sahdevcloud and the legacy sahdev addon can run side by side): keep looking.
  static bool _tryOtherAddon(http.Response response, String? token) =>
      _workingCandidateIndex == null &&
      token != null &&
      token.isNotEmpty &&
      (response.statusCode == 401 || response.statusCode == 403);

  Map<String, String> _headers(String? token) {
    final map = <String, String>{
      'Accept': 'application/json',
      'Content-Type': 'application/x-www-form-urlencoded; charset=utf-8',
    };
    if (token != null && token.isNotEmpty) {
      map['Authorization'] = 'Bearer $token';
      map['mobile_token'] = token;
      map['X-Mobile-Token'] = token;
    }
    return map;
  }

  /// Safely parses JSON without throwing FormatException on HTML or malformed bodies
  dynamic _parseJsonSafely(String? body) {
    if (body == null) return null;
    final trimmed = body.trim();
    if (trimmed.isEmpty || trimmed.startsWith('<') || trimmed.startsWith('<!DOCTYPE') || trimmed.startsWith('<html')) {
      return null;
    }
    try {
      return _plain(jsonDecode(trimmed));
    } catch (_) {
      return null;
    }
  }

  /// Message bodies keep their entities: the message renderer decodes those itself.
  static const _bodyKeys = {'message', 'body', 'html', 'content', 'reply', 'text', 'article', 'template_text'};

  /// WHMCS stores names, titles and notes HTML-escaped ("Smith &amp; Co"); show them as WHMCS does.
  dynamic _plain(dynamic v, [String key = '']) {
    if (v is String) return v.contains('&') && !_bodyKeys.contains(key) ? HtmlUtils.unescape(v) : v;
    if (v is Map) return <String, dynamic>{for (final e in v.entries) '${e.key}': _plain(e.value, '${e.key}')};
    if (v is List) return <dynamic>[for (final x in v) _plain(x, key)];
    return v;
  }

  /// Extracts readable error messages from response, never exposing raw HTML or cryptic parser exceptions
  String _extractErrorMessage(http.Response response, [String fallback = 'Request failed']) {
    final decoded = _parseJsonSafely(response.body);
    if (decoded is Map && decoded['message'] != null && decoded['message'].toString().isNotEmpty) {
      final message = decoded['message'].toString();
      // The WHMCS has an older Sahdev connector than this app (it gets new code by git pull).
      if (message.startsWith('Unsupported action') || message.startsWith('Unknown mobile action')) {
        return 'Your WHMCS has an older Sahdev connector that does not have this yet. Update the connector on WHMCS, then try again.';
      }
      return message;
    }

    final statusCode = response.statusCode;
    if (_redirectCodes.contains(statusCode)) {
      // _send does not follow a redirect to another site or to plain http.
      final to = Uri.tryParse(response.headers['location'] ?? '')?.host ?? '';
      return 'WHMCS sent the app to another address${to.isEmpty ? '' : ' ($to)'}. Pair again using the address your WHMCS uses.';
    }
    if (statusCode == 401 || statusCode == 403) {
      return 'Access Denied (HTTP $statusCode). Server firewall or WHMCS credentials refused the request.';
    }
    if (statusCode == 404) {
      return 'WHMCS endpoint not found (HTTP 404). Please verify your WHMCS URL.';
    }
    if (statusCode >= 500) {
      return 'WHMCS Server Error (HTTP $statusCode). Please check your WHMCS server error logs.';
    }

    final trimmed = response.body.trim();
    if (trimmed.startsWith('<')) {
      final titleMatch = RegExp(r'<title>(.*?)</title>', caseSensitive: false).firstMatch(trimmed);
      if (titleMatch != null && titleMatch.group(1) != null) {
        final title = titleMatch.group(1)!.trim();
        return 'Server returned HTML ($title - HTTP $statusCode). Please check your WHMCS System URL.';
      }
      return 'Server returned an HTML page (HTTP $statusCode) instead of JSON. Please verify your WHMCS URL.';
    }

    return fallback;
  }

  /// Called when the connector answers that this phone's sign-in is dead: the pairing was removed
  /// in WHMCS, the token expired, or the admin was disabled. The auth provider signs out.
  static void Function()? onSessionInvalid;

  /// The connector's answer to a dead mobile token (ajax.php in both addons). Its permission
  /// denials are HTTP 200 (MobileAccess), so a 401/403 with this text is about the token itself.
  static bool isDeadSession(http.Response response) {
    if (response.statusCode != 401 && response.statusCode != 403) return false;
    try {
      final decoded = jsonDecode(response.body);
      return decoded is Map && '${decoded['message'] ?? ''}'.contains('Mobile session expired or invalid');
    } catch (_) {
      return false;
    }
  }

  http.Response _seen(http.Response response, String? token) {
    if (token != null && token.isNotEmpty && isDeadSession(response)) {
      scheduleMicrotask(() => onSessionInvalid?.call());
    }
    return response;
  }

  /// What a failed request says on screen: plain words, never the raw exception, which can hold
  /// the request address and internal details.
  static String networkError(Object e) {
    if (e is TimeoutException) return 'WHMCS took too long to answer. Check the connection and try again.';
    if (e is TlsException) return 'Could not make a secure connection to WHMCS. Its SSL certificate may be invalid or expired.';
    if (e is SocketException || e is http.ClientException) return 'Could not reach WHMCS. Check the internet connection and try again.';
    return 'Something went wrong while talking to WHMCS. Try again.';
  }

  static const _redirectCodes = {301, 302, 303, 307, 308};

  /// A redirect the token may follow: https, on the same host give or take "www.".
  static bool sameSite(Uri from, Uri to) {
    String bare(String host) {
      final h = host.toLowerCase();
      return h.startsWith('www.') ? h.substring(4) : h;
    }

    return to.scheme == 'https' && bare(from.host) == bare(to.host);
  }

  /// One request, redirects followed by hand: never to another site or to plain http, so the
  /// token in the headers and body only goes to the WHMCS this phone was paired with.
  Future<http.Response> _send(String method, String url, Map<String, String> headers, Map<String, String>? body, Duration timeout) async {
    var uri = Uri.parse(url);
    for (var hops = 0;; hops++) {
      final request = http.Request(method, uri)
        ..followRedirects = false
        ..headers.addAll(headers);
      if (body != null) request.bodyFields = body;
      final response = await _client.send(request).then(http.Response.fromStream).timeout(timeout);
      final location = response.headers['location'];
      if (!_redirectCodes.contains(response.statusCode) || location == null || location.isEmpty || hops >= 3) return response;
      final next = uri.resolve(location);
      if (!sameSite(uri, next)) return response;
      uri = next;
    }
  }

  /// Sends a request to the first candidate endpoint that answers with JSON.
  ///
  /// The token goes in the headers and the POST body, never in the address: addresses end up in
  /// web server and proxy logs and in error text. Both addons read X-Mobile-Token (ajax.php).
  Future<http.Response> _withFallback({
    required String method,
    required String baseUrl,
    required String action,
    Map<String, String>? body,
    String? token,
    String extraQuery = '',
    Duration? timeout,
    String? module,
  }) async {
    final candidates = ApiConfig.candidateEndpoints(baseUrl, action, extraQuery);
    final headers = _headers(token);
    final reqTimeout = timeout ?? _timeout;

    Map<String, String>? postBody;
    if (method == 'POST') {
      postBody = Map<String, String>.from(body ?? const {});
      if (token != null && token.isNotEmpty) postBody.putIfAbsent('mobile_token', () => token);
    }

    // Prioritize the addon named by the caller, else the previously verified working endpoint candidate
    final ordered = candidateOrder(candidates, module: module);

    http.Response? lastResponse;
    int? refusedIdx;
    http.Response? refused;
    Exception? lastException;

    for (final idx in ordered) {
      try {
        final response = await _send(method, candidates[idx], headers, postBody, reqTimeout);
        lastResponse = response;

        // If response is valid JSON (not HTML), we found the right endpoint!
        if (_parseJsonSafely(response.body) != null) {
          if (_tryOtherAddon(response, token)) {
            if (refusedIdx == null) {
              refusedIdx = idx;
              refused = response;
            }
            continue;
          }
          _workingCandidateIndex = idx;
          return _seen(response, token);
        }
      } catch (e) {
        // A POST that timed out may still be running on WHMCS: the other addresses reach the same
        // ajax.php, so trying them would post the reply, payment or fix twice.
        if (method == 'POST' && e is TimeoutException) rethrow;
        lastException = e is Exception ? e : Exception(e.toString());
      }
    }
    return _seen(_noEndpoint(refusedIdx, refused, lastResponse, lastException), token);
  }

  /// No candidate accepted the request: report the first addon's refusal (and pin it, so a revoked
  /// token does not walk every candidate on each poll), else the last response or error.
  http.Response _noEndpoint(int? refusedIdx, http.Response? refused, http.Response? lastResponse, Exception? lastException) {
    if (refusedIdx != null && refused != null) {
      _workingCandidateIndex = refusedIdx;
      return refused;
    }
    if (lastResponse != null) {
      return lastResponse;
    }
    throw lastException ?? Exception("Failed to connect to WHMCS server.");
  }

  Future<http.Response> _postWithFallback({
    required String baseUrl,
    required String action,
    required Map<String, String> body,
    String? token,
    String extraQuery = '',
    Duration? timeout,
    String? module,
  }) =>
      _withFallback(method: 'POST', baseUrl: baseUrl, action: action, body: body, token: token, extraQuery: extraQuery, timeout: timeout, module: module);

  Future<http.Response> _getWithFallback({
    required String baseUrl,
    required String action,
    String? token,
    String extraQuery = '',
    Duration? timeout,
  }) =>
      _withFallback(method: 'GET', baseUrl: baseUrl, action: action, token: token, extraQuery: extraQuery, timeout: timeout);

  /// Direct credentials login
  Future<ApiResponse<Map<String, dynamic>>> login({
    required String baseUrl,
    required String username,
    required String password,
    String deviceName = 'Android Staff Phone',
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_login',
        body: {
          'username': username,
          'password': password,
          'device_name': deviceName,
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }

      final errorMsg = _extractErrorMessage(response, 'Login failed. Please check credentials.');
      return ApiResponse(success: false, message: errorMsg);
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// QR Code Pairing Token verification
  Future<ApiResponse<Map<String, dynamic>>> qrVerify({
    required String baseUrl,
    required String pairingCode,
    String deviceName = 'Android Staff Phone',
    String? module,
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        module: module,
        action: 'mobile_qr_verify',
        body: {
          'code': pairingCode,
          'device_name': deviceName,
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }

      final errorMsg = _extractErrorMessage(response, 'QR Code pairing code expired or invalid.');
      return ApiResponse(success: false, message: errorMsg);
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// The last full queue answer, so the alert poll can reuse what the Chats screen just fetched.
  static ({String key, DateTime at, ApiResponse<Map<String, dynamic>> res})? _lastQueue;

  /// Adaptive queue polling. [reuseWithin]: answer from a full queue fetched that recently for the
  /// same WHMCS and token instead of asking again (the alert poll and the Chats screen overlap).
  Future<ApiResponse<Map<String, dynamic>>> pollQueue({
    required String baseUrl,
    required String token,
    String filter = 'all',
    int afterMsgId = 0,
    Duration? reuseWithin,
  }) async {
    final key = '$baseUrl|$token';
    final full = filter == 'all' && afterMsgId == 0;
    final last = _lastQueue;
    if (full && reuseWithin != null && last != null && last.key == key && DateTime.now().difference(last.at) < reuseWithin) {
      return last.res;
    }
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_poll',
        token: token,
        extraQuery: "filter=${Uri.encodeComponent(filter)}&after_msg_id=$afterMsgId",
        timeout: const Duration(seconds: 10),
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200) {
        if (decoded['status'] == 'success') {
          final res = ApiResponse<Map<String, dynamic>>(success: true, data: decoded);
          if (full) _lastQueue = (key: key, at: DateTime.now(), res: res);
          return res;
        }
      }
      if (response.statusCode == 401 || response.statusCode == 403) {
        return ApiResponse(success: false, message: 'unauthorized');
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Polling error'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch chat message history for active session
  Future<ApiResponse<Map<String, dynamic>>> getChatHistory({
    required String baseUrl,
    required String token,
    required int sessionId,
    int limit = 60,
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_chat_history',
        token: token,
        extraQuery: "session_id=$sessionId&limit=$limit",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200) {
        if (decoded['status'] == 'success') {
          return ApiResponse(success: true, data: decoded);
        }
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load messages'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// One picture of a live chat message (connector 6.10.88+). Null when it cannot be read.
  Future<Uint8List?> getChatImage({
    required String baseUrl,
    required String token,
    required int sessionId,
    required String id,
  }) =>
      _picture(baseUrl, token, 'mobile_chat_image', 'session_id=$sessionId', id);

  /// One picture attached to a ticket, reply or note (connector 6.10.92+). Null when it cannot be read.
  Future<Uint8List?> getTicketImage({required String baseUrl, required String token, required int ticketId, required String id}) =>
      _picture(baseUrl, token, 'mobile_ticket_image', 'ticket_id=$ticketId', id);

  Future<Uint8List?> _picture(String baseUrl, String token, String action, String of, String id) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: action,
        token: token,
        extraQuery: "$of&i=${Uri.encodeQueryComponent(id)}",
      );
      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && decoded['status'] == 'success' && decoded['data'] is String) {
        return base64Decode(decoded['data'] as String);
      }
    } catch (_) {
      // PictureThumb says "Picture did not load".
    }
    return null;
  }

  /// Send message as human staff agent
  Future<ApiResponse<Map<String, dynamic>>> sendMessage({
    required String baseUrl,
    required String token,
    required int sessionId,
    required String message,
    List<Uint8List> images = const [], // connector 6.10.92+
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_send',
        token: token,
        body: {
          'session_id': sessionId.toString(),
          'message': message,
          if (images.isNotEmpty) 'images': PictureDraft.encode(images),
        },
        timeout: images.isEmpty ? null : _uploadTimeout,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(
        success: false,
        message: _extractErrorMessage(response, 'Failed to deliver message'),
      );
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Ban the chat's visitor for good ([hours] 0), suspend them for [hours], or lift the ban ([hours] null). Connector 6.10.14+.
  Future<ApiResponse<Map<String, dynamic>>> banVisitor({
    required String baseUrl,
    required String token,
    required int sessionId,
    int? hours,
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_chat_ban',
        token: token,
        body: {
          'session_id': sessionId.toString(),
          if (hours == null) 'lift': '1' else 'hours': hours.toString(),
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Your WHMCS needs Sahdev 6.10.14 or later to ban visitors.'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// 1-Tap Take Over / Release to AI
  Future<ApiResponse<Map<String, dynamic>>> takeover({
    required String baseUrl,
    required String token,
    required int sessionId,
    required bool takeover,
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_takeover',
        token: token,
        body: {
          'session_id': sessionId.toString(),
          'takeover': takeover ? '1' : '0',
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to update takeover status'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Edit a staff message in live chat
  Future<ApiResponse<Map<String, dynamic>>> editChatMessage({
    required String baseUrl,
    required String token,
    required int sessionId,
    required int messageId,
    required String newText,
    bool notifyClient = false,
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_chat_edit_msg',
        token: token,
        body: {
          'session_id': sessionId.toString(),
          'message_id': messageId.toString(),
          'new_text': newText,
          'notify_client': notifyClient ? '1' : '0',
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(
        success: false,
        message: _extractErrorMessage(response, 'Failed to edit message'),
      );
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Delete a staff message in live chat
  Future<ApiResponse<Map<String, dynamic>>> deleteChatMessage({
    required String baseUrl,
    required String token,
    required int sessionId,
    required int messageId,
    bool notifyClient = false,
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_chat_delete_msg',
        token: token,
        body: {
          'session_id': sessionId.toString(),
          'message_id': messageId.toString(),
          'notify_client': notifyClient ? '1' : '0',
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(
        success: false,
        message: _extractErrorMessage(response, 'Failed to delete message'),
      );
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// AI Co-Pilot Reply Assist
  Future<ApiResponse<String>> suggestAiReply({
    required String baseUrl,
    required String token,
    required int sessionId,
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_ai_suggest',
        token: token,
        extraQuery: "session_id=$sessionId",
        timeout: const Duration(seconds: 25),
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded['suggestion'] ?? '');
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'AI suggestion unavailable'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch contextual client card details
  Future<ApiResponse<Map<String, dynamic>>> getClientDetails({
    required String baseUrl,
    required String token,
    int? clientId,
    int? sessionId,
  }) async {
    try {
      var query = '';
      if (clientId != null && clientId > 0) query += "&client_id=$clientId";
      if (sessionId != null && sessionId > 0) query += "&session_id=$sessionId";

      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_client_info',
        token: token,
        extraQuery: query,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load client profile'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch canned responses
  Future<ApiResponse<List<dynamic>>> getCannedResponses({
    required String baseUrl,
    required String token,
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_canned_responses',
        token: token,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded['responses'] ?? []);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load canned macros'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Create new canned response
  Future<ApiResponse<Map<String, dynamic>>> createCannedResponse({
    required String baseUrl,
    required String token,
    required String title,
    required String shortcut,
    required String content,
    String category = 'General',
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_canned_responses_create',
        token: token,
        body: {
          'title': title,
          'shortcut': shortcut,
          'content': content,
          'category': category,
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to create canned response'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Update an existing canned response
  Future<ApiResponse<Map<String, dynamic>>> updateCannedResponse({
    required String baseUrl,
    required String token,
    required int id,
    required String title,
    required String shortcut,
    required String content,
    String category = 'General',
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_canned_responses_update',
        token: token,
        body: {
          'id': id.toString(),
          'title': title,
          'shortcut': shortcut,
          'content': content,
          'category': category,
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to update canned response'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Delete a canned response
  Future<ApiResponse<Map<String, dynamic>>> deleteCannedResponse({
    required String baseUrl,
    required String token,
    required int id,
  }) async {
    try {
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_canned_responses_delete',
        token: token,
        body: {
          'id': id.toString(),
        },
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to delete canned response'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Get 1-click Single Sign-On (SSO) URL for service / cPanel
  Future<ApiResponse<Map<String, dynamic>>> getServiceSsoUrl({
    required String baseUrl,
    required String token,
    required int serviceId,
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_service_sso',
        token: token,
        extraQuery: 'service_id=$serviceId',
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to generate cPanel SSO link'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch WHMCS Tickets list
  Future<ApiResponse<Map<String, dynamic>>> getTickets({
    required String baseUrl,
    required String token,
    String status = 'all',
    String search = '',
    int page = 1,
    int limit = 25,
    String sort = '',
    String updatedSince = '', // offline sync: only tickets changed since the last answer's server_time
  }) async {
    try {
      final since = updatedSince.isEmpty ? '' : '&updated_since=${Uri.encodeComponent(updatedSince)}';
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_tickets',
        token: token,
        extraQuery: "status=${Uri.encodeComponent(status)}&search=${Uri.encodeComponent(search)}&page=$page&limit=$limit&sort=${Uri.encodeComponent(sort)}$since",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load tickets'));
    } catch (e) {
      return ApiResponse.failed(e);
    }
  }

  /// Fetch single ticket with conversation thread and notes
  Future<ApiResponse<Map<String, dynamic>>> getTicketDetails({
    required String baseUrl,
    required String token,
    required int ticketId,
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_ticket_detail',
        token: token,
        extraQuery: "ticket_id=$ticketId",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load ticket details'));
    } catch (e) {
      return ApiResponse.failed(e);
    }
  }

  /// Submit reply or private staff note to ticket
  Future<ApiResponse<Map<String, dynamic>>> replyTicket({
    required String baseUrl,
    required String token,
    required int ticketId,
    required String message,
    bool isNote = false,
    String? status,
    int? basedOnReplyId, // a reply queued offline: the connector saves it as a note if the ticket moved on
    List<Uint8List> images = const [], // connector 6.10.92+
  }) async {
    try {
      final body = <String, String>{
        'ticket_id': ticketId.toString(),
        'message': message,
        'is_note': isNote ? '1' : '0',
      };
      if (status != null && status.isNotEmpty) {
        body['status'] = status;
      }
      if (basedOnReplyId != null) body['based_on_reply_id'] = '$basedOnReplyId';
      if (images.isNotEmpty) body['images'] = PictureDraft.encode(images);
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_ticket_reply',
        token: token,
        body: body,
        timeout: images.isEmpty ? null : _uploadTimeout,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to submit ticket reply'));
    } catch (e) {
      return ApiResponse.failed(e);
    }
  }

  /// Create a new ticket on behalf of a client from mobile
  Future<ApiResponse<Map<String, dynamic>>> createTicket({
    required String baseUrl,
    required String token,
    required int clientId,
    int? deptId,
    required String subject,
    required String message,
    String priority = 'Medium',
    String serviceRef = '',
  }) async {
    try {
      final body = <String, String>{
        'client_id': clientId.toString(),
        if (deptId != null && deptId > 0) 'dept_id': deptId.toString(),
        'subject': subject,
        'message': message,
        'priority': priority,
        if (serviceRef.isNotEmpty) 'service': serviceRef, // related service: "S12" or "D7"
      };
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_ticket_create',
        token: token,
        body: body,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to create ticket'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Generate AI Analysis, intent-based response, or rewrite draft
  Future<ApiResponse<Map<String, dynamic>>> analyzeTicketAi({
    required String baseUrl,
    required String token,
    required int ticketId,
    String tone = 'Professional',
    String intent = 'auto',
    int intensity = 3,
    String customInstruction = '',
    String model = '',
    String technicalContext = '',
    bool feedSummary = true,
    bool includeNotes = true,
    bool includeTools = true,
    String rewriteDraft = '',
    bool scoreDraft = false,
    bool includeHistory = false,
    int providerId = 0,
    String diagnosticMethod = '',
    bool forceRegenerate = false,
    String refine = '',
    String refineDraft = '',
    List<String> refineTurns = const [],
    List<int> excludeMessages = const [],
    bool refineFull = false,
  }) async {
    try {
      final body = <String, String>{
        'ticket_id': ticketId.toString(),
        'tone': tone,
        'intent': intent,
        'intensity': intensity.toString(),
        'custom_instruction': customInstruction,
        'instruction': customInstruction,
        'model': model,
        'technical_context': technicalContext,
        // The WHMCS panel's names (6.7.2+), with the older names for older connectors.
        'use_summary': feedSummary ? '1' : '0',
        'include_admin_notes': includeNotes ? '1' : '0',
        'feed_summary': feedSummary ? '1' : '0',
        'include_notes': includeNotes ? '1' : '0',
        'include_tools': includeTools ? '1' : '0',
        'include_history': includeHistory ? '1' : '0',
        if (providerId > 0) 'provider_id': '$providerId',
        if (diagnosticMethod.isNotEmpty) 'diagnostic_method': diagnosticMethod,
        if (forceRegenerate) 'force_regenerate': '1',
        if (refine.isNotEmpty) 'refine': refine,
        // Refining in rounds (connector 6.9.44+): the edited draft, every request so far, replies left out.
        if (refineDraft.isNotEmpty) 'refine_draft': refineDraft,
        if (refineTurns.isNotEmpty) 'refine_turns': jsonEncode(refineTurns),
        if (excludeMessages.isNotEmpty) 'exclude_messages': excludeMessages.join(','),
        if (refineFull) 'refine_full': '1',
      };
      if (rewriteDraft.isNotEmpty) {
        body['rewrite_draft'] = rewriteDraft;
      }
      if (scoreDraft) {
        body['score_draft'] = '1';
      }

      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_ticket_ai_analyze',
        token: token,
        body: body,
        // Server checks and a deep dive can take as long as on the WHMCS panel.
        timeout: const Duration(seconds: 120),
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to analyze ticket with AI'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Update ticket status, priority, department, or assigned staff flag
  Future<ApiResponse<void>> updateTicketStatus({
    required String baseUrl,
    required String token,
    required int ticketId,
    String? status,
    String? priority,
    int? deptId,
    int? flag,
  }) async {
    try {
      final body = <String, String>{
        'ticket_id': ticketId.toString(),
      };
      if (status != null) body['status'] = status;
      if (priority != null) body['priority'] = priority;
      if (deptId != null) body['dept_id'] = deptId.toString();
      if (flag != null) body['flag'] = flag.toString();

      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_ticket_update',
        token: token,
        body: body,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to update ticket'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch WHMCS clients list
  Future<ApiResponse<Map<String, dynamic>>> getClients({
    required String baseUrl,
    required String token,
    String search = '',
    String status = 'all',
    int page = 1,
    int limit = 25,
    String sort = '',
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_clients',
        token: token,
        extraQuery: "search=${Uri.encodeComponent(search)}&status=${Uri.encodeComponent(status)}&page=$page&limit=$limit&sort=${Uri.encodeComponent(sort)}",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load clients'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch full client profile
  Future<ApiResponse<Map<String, dynamic>>> getClientProfile({
    required String baseUrl,
    required String token,
    required int clientId,
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_client_detail',
        token: token,
        extraQuery: "client_id=$clientId",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load client profile'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch WHMCS services list
  Future<ApiResponse<Map<String, dynamic>>> getServices({
    required String baseUrl,
    required String token,
    String search = '',
    String status = 'all',
    int page = 1,
    int limit = 25,
    String sort = '',
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_services',
        token: token,
        extraQuery: "search=${Uri.encodeComponent(search)}&status=${Uri.encodeComponent(status)}&page=$page&limit=$limit&sort=${Uri.encodeComponent(sort)}",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load services'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch WHMCS invoices list
  Future<ApiResponse<Map<String, dynamic>>> getInvoices({
    required String baseUrl,
    required String token,
    String status = 'all',
    String search = '',
    int page = 1,
    int limit = 25,
    String sort = '',
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_invoices',
        token: token,
        extraQuery: "status=${Uri.encodeComponent(status)}&search=${Uri.encodeComponent(search)}&page=$page&limit=$limit&sort=${Uri.encodeComponent(sort)}",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load invoices'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Add private staff note to client profile
  Future<ApiResponse<Map<String, dynamic>>> addClientNote({
    required String baseUrl,
    required String token,
    required int clientId,
    required String note,
  }) async {
    try {
      final body = <String, String>{
        'client_id': clientId.toString(),
        'note': note,
      };
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_client_add_note',
        token: token,
        body: body,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to add client note'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Update service status (Suspend, Unsuspend, Terminate, Active)
  Future<ApiResponse<Map<String, dynamic>>> updateServiceStatus({
    required String baseUrl,
    required String token,
    required int serviceId,
    required String status,
    String? reason,
    String? suspendReason,
  }) async {
    try {
      final actualReason = reason ?? suspendReason;
      final body = <String, String>{
        'service_id': serviceId.toString(),
        'status': status,
      };
      if (actualReason != null && actualReason.isNotEmpty) {
        body['reason'] = actualReason;
      }

      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_service_update_status',
        token: token,
        body: body,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to update service status'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Fetch full invoice details with line items
  Future<ApiResponse<Map<String, dynamic>>> getInvoiceDetails({
    required String baseUrl,
    required String token,
    required int invoiceId,
  }) async {
    try {
      final response = await _getWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_invoice_detail',
        token: token,
        extraQuery: "invoice_id=$invoiceId",
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not load invoice details'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Mark an invoice as Paid
  Future<ApiResponse<Map<String, dynamic>>> markInvoicePaid({
    required String baseUrl,
    required String token,
    required int invoiceId,
  }) async {
    try {
      final body = <String, String>{
        'invoice_id': invoiceId.toString(),
      };
      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_invoice_mark_paid',
        token: token,
        body: body,
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Failed to mark invoice as paid'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Register FCM push notification token with WHMCS backend
  Future<ApiResponse<Map<String, dynamic>>> registerFcmToken({
    required String baseUrl,
    required String token,
    required String fcmToken,
    String deviceName = 'Android Staff Phone',
    String platform = 'android',
    String appVersion = '1.0.0',
    String? deviceId,
  }) async {
    try {
      final body = <String, String>{
        'fcm_token': fcmToken,
        'device_name': deviceName,
        'platform': platform,
        'app_version': appVersion,
      };
      if (deviceId != null && deviceId.isNotEmpty) {
        body['device_id'] = deviceId;
      }

      final response = await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_register_fcm',
        token: token,
        body: body,
        timeout: const Duration(seconds: 10),
      );

      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200) {
        if (decoded['status'] == 'success') {
          return ApiResponse(success: true, data: decoded);
        }
      }
      return ApiResponse(success: false, message: _extractErrorMessage(response, 'Could not register FCM token'));
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }

  /// Unregister FCM token on logout
  Future<void> unregisterFcmToken({
    required String baseUrl,
    required String token,
    required String fcmToken,
  }) async {
    try {
      await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_unregister_fcm',
        token: token,
        body: {'fcm_token': fcmToken},
        timeout: const Duration(seconds: 5),
      );
    } catch (_) {}
  }

  /// Logout and revoke token
  Future<void> logout({required String baseUrl, required String token, String? fcmToken}) async {
    try {
      final body = <String, String>{};
      if (fcmToken != null && fcmToken.isNotEmpty) {
        body['fcm_token'] = fcmToken;
      }
      await _postWithFallback(
        baseUrl: baseUrl,
        action: 'mobile_logout',
        token: token,
        body: body,
        timeout: const Duration(seconds: 5),
      );
    } catch (_) {}
  }

  /// Any mobile_* action, for the screens under lib/features/: GET for reads, POST for writes,
  /// with the same endpoint fallback, token and error handling as the named calls above.
  Future<ApiResponse<Map<String, dynamic>>> request({
    required String baseUrl,
    required String token,
    required String action,
    Map<String, String> params = const {},
    bool post = false,
    Duration? timeout,
  }) async {
    try {
      final response = post
          ? await _postWithFallback(baseUrl: baseUrl, action: action, token: token, body: params, timeout: timeout)
          : await _getWithFallback(
              baseUrl: baseUrl, action: action, token: token, extraQuery: Uri(queryParameters: params).query, timeout: timeout);
      final decoded = _parseJsonSafely(response.body);
      if (decoded is Map<String, dynamic> && response.statusCode == 200 && decoded['status'] == 'success') {
        return ApiResponse(success: true, data: decoded);
      }
      return ApiResponse(
        success: false,
        message: _extractErrorMessage(response),
        errorCode: decoded is Map<String, dynamic> ? decoded['error_code']?.toString() : null,
      );
    } catch (e) {
      return ApiResponse(success: false, message: networkError(e));
    }
  }
}
