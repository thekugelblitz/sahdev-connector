import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_api.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_live.dart';

const _live = {'url': 'wss://sahdev.app/ws/app/test-key', 'channel': 'private-chat-inbox.12'};

CloudChatApi _api(Object? live, {List<String>? asked}) => CloudChatApi(
      baseUrl: 'https://sahdev.app',
      token: 'sdca_test_token',
      client: MockClient((req) async {
        asked?.add('${req.method} ${req.url.path} ${req.body}');
        if (live is int) return http.Response('{"status":"error","code":"not_found"}', live);
        if (req.method == 'GET') return http.Response(jsonEncode({'status': 'success', 'live': live}), 200);
        return http.Response(jsonEncode({'status': 'success', 'auth': 'test-key:sig', 'channel': _live['channel']}), 200);
      }),
    );

Future<void> _until(bool Function() ok) async {
  for (var i = 0; i < 300 && !ok(); i++) {
    await Future<void>.delayed(const Duration(milliseconds: 10));
  }
  expect(ok(), isTrue);
}

void main() {
  test('subscribes with Cloud\'s signature, pokes on a change and once more when the socket drops', () async {
    final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    final got = <Map>[];
    WebSocket? sock;
    server.listen((req) async {
      final ws = sock = await WebSocketTransformer.upgrade(req);
      ws.add(jsonEncode({'event': 'pusher:connection_established', 'data': jsonEncode({'socket_id': '12.34', 'activity_timeout': 30})}));
      ws.listen((m) {
        final j = jsonDecode('$m') as Map;
        got.add(j);
        if (j['event'] == 'pusher:subscribe') {
          ws.add(jsonEncode({'event': 'pusher_internal:subscription_succeeded', 'channel': (j['data'] as Map)['channel'], 'data': '{}'}));
        }
      });
    });
    final asked = <String>[];
    var pokes = 0;
    final live = CloudChatLive(_api(_live, asked: asked), () => pokes++, connect: (url) {
      expect(url, 'wss://sahdev.app/ws/app/test-key?protocol=7&client=sahdev-app&version=1.0');
      return WebSocket.connect('ws://127.0.0.1:${server.port}');
    });

    live.start();
    await _until(() => live.up);
    expect(got.single, {'event': 'pusher:subscribe', 'data': {'channel': 'private-chat-inbox.12', 'auth': 'test-key:sig'}});
    expect(asked, ['GET /api/chat-app/v1/live ', 'POST /api/chat-app/v1/live {"socket_id":"12.34"}']);
    expect(pokes, 1, reason: 'catches up once subscribed');

    sock!.add(jsonEncode({'event': 'poke', 'channel': 'private-chat-inbox.99', 'data': '{}'})); // not ours
    sock!.add(jsonEncode({'event': 'poke', 'channel': 'private-chat-inbox.12', 'data': '{}'}));
    await _until(() => pokes == 2);

    await sock!.close();
    await _until(() => !live.up);
    expect(pokes, 3, reason: 'a drop pokes once, so polling goes back to its usual pace');

    live.stop();
    await server.close(force: true);
  });

  test('stays off when Cloud has live updates off, is older, or names another host or a plain socket', () async {
    for (final answer in <Object?>[null, 404, {'url': 'wss://evil.test/ws/app/k', 'channel': 'c'}, {'url': 'ws://sahdev.app/ws/app/k', 'channel': 'c'}]) {
      var connects = 0;
      final live = CloudChatLive(_api(answer), () {}, connect: (url) async {
        connects++;
        throw const SocketException('not expected');
      });
      live.start();
      await Future<void>.delayed(const Duration(milliseconds: 50));
      expect(connects, 0, reason: '$answer');
      expect(live.up, isFalse);
      live.stop();
    }
  });
}
