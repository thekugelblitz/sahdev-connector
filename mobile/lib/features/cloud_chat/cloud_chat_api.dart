import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';
import 'package:http/http.dart' as http;
import 'package:http_parser/http_parser.dart' show MediaType;

/// Sahdev Chat on Sahdev Cloud (no WHMCS): `/api/chat-app/v1`, contract `contracts/chat-app-v1.md` in
/// sahdev-cloud. One pairing is one person in one workspace; the device token goes in the Authorization
/// header only, never in a URL or a log.
class CloudChatApi {
  static const defaultUrl = 'https://sahdev.app';
  static const _path = '/api/chat-app/v1';

  final String baseUrl;
  final String? token;
  final http.Client _client;

  CloudChatApi({required this.baseUrl, this.token, http.Client? client}) : _client = client ?? http.Client();

  /// The pairing code and Cloud address from a scanned QR (`{"type":"sahdev-chat-pair",...}`) or a typed
  /// code (`ABCD-EFGH-JKLM`, any case, with or without dashes). Null when it is neither, or the address is
  /// not https: the device name and push address go to that host.
  static ({String url, String code})? parsePairing(String raw) {
    final text = raw.trim();
    if (text.startsWith('{')) {
      try {
        final j = jsonDecode(text);
        if (j is! Map || j['type'] != 'sahdev-chat-pair') return null;
        final url = Uri.tryParse('${j['url'] ?? ''}');
        final code = '${j['code'] ?? ''}'.trim();
        if (url == null || url.scheme != 'https' || url.host.isEmpty || code.isEmpty) return null;
        return (url: url.origin, code: code);
      } catch (_) {
        return null;
      }
    }
    final code = text.toUpperCase().replaceAll(RegExp(r'[\s-]'), '');
    if (!RegExp(r'^[A-HJ-NP-Z2-9]{12}$').hasMatch(code)) return null;
    return (url: defaultUrl, code: code);
  }

  /// `POST /pair`: the new token and who this phone answers chats as.
  Future<CloudChatPairing> pair({required String code, required String deviceName, String? fcmToken}) async {
    final j = await _send('POST', '/pair', body: {
      'code': code,
      'device_name': deviceName,
      if (fcmToken != null && fcmToken.isNotEmpty) 'fcm_token': fcmToken,
    }, auth: false);
    return CloudChatPairing.fromJson(baseUrl, '${j['token'] ?? ''}', j);
  }

  /// `GET /me`: the workspace, person and device; checks the token.
  Future<Map<String, dynamic>> me() => _send('GET', '/me');

  /// `GET /chats`: one tab ([filter] waiting, staff, ai, closed or all) with the counts of every tab.
  Future<CloudChatList> chats({String filter = 'waiting', bool test = false}) async =>
      CloudChatList.fromJson(await _send('GET', '/chats?filter=$filter&test=${test ? 1 : 0}'));

  /// `GET /chats/{id}`: the chat with its messages; Cloud marks it seen.
  Future<CloudChatThread> chat(int id) async => CloudChatThread.fromJson(_map((await _send('GET', '/chats/$id'))['chat']));

  /// `POST /chats/{id}/{action}`: take, reply (with [body]), release or close. Returns the chat after it.
  Future<CloudChatThread> act(int id, String action, {String? body}) async =>
      CloudChatThread.fromJson(_map((await _send('POST', '/chats/$id/$action', body: body == null ? {} : {'body': body}))['chat']));

  /// `POST /chats/{id}/file`: sends one picture as this person, who takes the chat. Returns the chat after it.
  Future<CloudChatThread> sendPicture(int id, Uint8List bytes, String type) async {
    final file = http.MultipartFile.fromBytes('file', bytes,
        filename: 'picture.${type.split('/').last.replaceFirst('jpeg', 'jpg')}', contentType: MediaType.parse(type));
    return CloudChatThread.fromJson(_map((await _send('POST', '/chats/$id/file', file: file))['chat']));
  }

  /// The picture behind a message's signed link (no token needed, and none is sent). Null when it does not load.
  Future<Uint8List?> picture(String url) async {
    try {
      final res = await _client.get(Uri.parse(url)).timeout(const Duration(seconds: 30));
      return res.statusCode == 200 ? res.bodyBytes : null;
    } catch (_) {
      return null;
    }
  }

  /// `PUT /device/push`: this phone's push address, or null to stop pushes. Returns whether push is on.
  Future<bool> setPush(String? fcmToken) async => (await _send('PUT', '/device/push', body: {'fcm_token': fcmToken}))['push'] == true;

  /// `DELETE /device`: signs this phone out; the token stops working at once.
  Future<void> signOut() => _send('DELETE', '/device');

  /// `GET /live`: where the live socket is and this workspace's channel, or null while live updates are off.
  Future<CloudChatLiveInfo?> live() async {
    final l = (await _send('GET', '/live'))['live'];
    if (l is! Map) return null;
    final url = Uri.tryParse('${l['url'] ?? ''}');
    final channel = '${l['channel'] ?? ''}';
    // Only an encrypted socket to the paired Cloud host.
    if (url == null || url.scheme != 'wss' || url.host != Uri.parse(baseUrl).host || channel.isEmpty) return null;
    return CloudChatLiveInfo(url.toString(), channel);
  }

  /// `POST /live`: Cloud's signature for this phone's own workspace channel on socket [socketId].
  Future<String> liveAuth(String socketId) async => '${(await _send('POST', '/live', body: {'socket_id': socketId}))['auth'] ?? ''}';

  Future<Map<String, dynamic>> _send(String method, String path, {Map<String, dynamic>? body, http.MultipartFile? file, bool auth = true}) async {
    final uri = Uri.parse('$baseUrl$_path$path');
    final http.BaseRequest req = file == null ? http.Request(method, uri) : (http.MultipartRequest(method, uri)..files.add(file));
    req.headers['Accept'] = 'application/json';
    if (auth) req.headers['Authorization'] = 'Bearer ${token ?? ''}';
    if (body != null && req is http.Request) {
      req.headers['Content-Type'] = 'application/json';
      req.body = jsonEncode(body);
    }
    final http.Response res;
    try {
      res = await http.Response.fromStream(await _client.send(req).timeout(Duration(seconds: file == null ? 20 : 90)));
    } on TimeoutException {
      throw const CloudChatError(0, 'network', 'Sahdev Chat did not answer. Check the connection and try again.');
    } catch (_) {
      throw const CloudChatError(0, 'network', 'Could not reach Sahdev Chat. Check the connection and try again.');
    }
    Map<String, dynamic> j = {};
    try {
      j = _map(jsonDecode(res.body));
    } catch (_) {}
    if (res.statusCode >= 200 && res.statusCode < 300) return j;
    throw CloudChatError(
      res.statusCode,
      '${j['code'] ?? 'http_${res.statusCode}'}',
      '${j['message'] ?? 'Sahdev Chat answered ${res.statusCode}.'}',
      retryAfter: int.tryParse(res.headers['retry-after'] ?? ''),
    );
  }
}

Map<String, dynamic> _map(dynamic v) => v is Map ? v.map((k, v) => MapEntry('$k', v)) : <String, dynamic>{};

/// The live socket's address and the workspace channel (`GET /live`).
class CloudChatLiveInfo {
  final String url, channel;
  const CloudChatLiveInfo(this.url, this.channel);
}

class CloudChatError implements Exception {
  final int status;
  final String code;
  final String message;
  final int? retryAfter;
  const CloudChatError(this.status, this.code, this.message, {this.retryAfter});

  /// Any 401 means: sign this workspace out on this phone.
  bool get signedOut => status == 401;

  @override
  String toString() => 'CloudChatError($status, $code)';
}

/// A saved Sahdev Chat pairing: Cloud address, device token and who it answers as.
class CloudChatPairing {
  final String url, token;
  final int workspaceId, userId;
  final String workspaceName, userName;
  const CloudChatPairing({
    required this.url,
    required this.token,
    required this.workspaceId,
    required this.workspaceName,
    required this.userId,
    required this.userName,
  });

  factory CloudChatPairing.fromJson(String url, String token, Map<String, dynamic> j) {
    final w = _map(j['workspace']), u = _map(j['user']);
    return CloudChatPairing(
      url: url,
      token: token,
      workspaceId: int.tryParse('${w['id']}') ?? 0,
      workspaceName: '${w['name'] ?? 'Sahdev Chat'}',
      userId: int.tryParse('${u['id']}') ?? 0,
      userName: '${u['name'] ?? ''}',
    );
  }

  Map<String, dynamic> toJson() => {
        'url': url,
        'token': token,
        'workspace': {'id': workspaceId, 'name': workspaceName},
        'user': {'id': userId, 'name': userName},
      };

  static CloudChatPairing? tryParse(String? raw) {
    if (raw == null || raw.isEmpty) return null;
    try {
      final j = _map(jsonDecode(raw));
      final p = CloudChatPairing.fromJson('${j['url'] ?? ''}', '${j['token'] ?? ''}', j);
      return p.url.isEmpty || p.token.isEmpty ? null : p;
    } catch (_) {
      return null;
    }
  }

  CloudChatApi api({http.Client? client}) => CloudChatApi(baseUrl: url, token: token, client: client);
}

class CloudChatSummary {
  final int id;
  final String? name;
  final String status, last, bubble;
  final DateTime? at;
  final int? assignedUserId;
  final bool unread;
  const CloudChatSummary({
    required this.id,
    this.name,
    required this.status,
    required this.last,
    required this.bubble,
    this.at,
    this.assignedUserId,
    this.unread = false,
  });

  factory CloudChatSummary.fromJson(Map<String, dynamic> j) => CloudChatSummary(
        id: int.tryParse('${j['id']}') ?? 0,
        name: j['name'] == null ? null : '${j['name']}',
        status: '${j['status'] ?? ''}',
        last: '${j['last'] ?? ''}',
        bubble: '${j['bubble'] ?? ''}',
        at: DateTime.tryParse('${j['at'] ?? ''}')?.toLocal(),
        assignedUserId: int.tryParse('${j['assigned_user_id']}'),
        unread: j['unread'] == true,
      );
}

class CloudChatList {
  final Map<String, int> counts;
  final List<CloudChatSummary> chats;
  const CloudChatList(this.counts, this.chats);

  factory CloudChatList.fromJson(Map<String, dynamic> j) => CloudChatList(
        _map(j['counts']).map((k, v) => MapEntry(k, int.tryParse('$v') ?? 0)),
        [for (final c in (j['chats'] is List ? j['chats'] as List : const [])) CloudChatSummary.fromJson(_map(c))],
      );
}

class CloudChatMessage {
  final int id;
  /// visitor, ai, staff or system; anything else (a lookup line) shows as a note.
  final String author;
  final String body;
  final DateTime? at;
  final String? by, model;

  /// The signed link of a photo, good for 10 to 20 minutes; null for text and other files.
  final String? picture;
  const CloudChatMessage({required this.id, required this.author, required this.body, this.at, this.by, this.model, this.picture});

  static String? _picture(dynamic file) {
    final url = file is Map && file['image'] == true ? Uri.tryParse('${file['url'] ?? ''}') : null;
    return url != null && url.scheme == 'https' ? url.toString() : null;
  }

  factory CloudChatMessage.fromJson(Map<String, dynamic> j) => CloudChatMessage(
        id: int.tryParse('${j['id']}') ?? 0,
        author: '${j['author'] ?? 'system'}',
        body: '${j['body'] ?? ''}',
        at: DateTime.tryParse('${j['at'] ?? ''}')?.toLocal(),
        by: j['by'] == null ? null : '${j['by']}',
        model: j['model'] == null ? null : '${j['model']}',
        picture: _picture(j['file']),
      );
}

class CloudChatThread {
  final int id;
  final String? name, email, pageUrl, assignee;
  final String status, bubble;
  final bool test, verified;
  final List<CloudChatMessage> messages;
  const CloudChatThread({
    required this.id,
    this.name,
    this.email,
    this.pageUrl,
    this.assignee,
    required this.status,
    required this.bubble,
    this.test = false,
    this.verified = false,
    this.messages = const [],
  });

  factory CloudChatThread.fromJson(Map<String, dynamic> j) {
    String? s(String k) => j[k] == null || '${j[k]}'.isEmpty ? null : '${j[k]}';
    return CloudChatThread(
      id: int.tryParse('${j['id']}') ?? 0,
      name: s('name'),
      email: s('email'),
      pageUrl: s('page_url'),
      assignee: s('assignee'),
      status: '${j['status'] ?? ''}',
      bubble: '${j['bubble'] ?? ''}',
      test: j['test'] == true,
      verified: j['verified'] == true,
      messages: [for (final m in (j['messages'] is List ? j['messages'] as List : const [])) CloudChatMessage.fromJson(_map(m))],
    );
  }
}
