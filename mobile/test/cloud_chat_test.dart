import 'dart:convert';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_api.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_list_screen.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_pair_screen.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_state.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_store.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_thread_screen.dart';
import 'package:sahdev_mobile/services/notification_prefs.dart';
import 'package:shared_preferences/shared_preferences.dart';

const _base = 'https://sahdev.app';
const _token = 'sdca_test_token';

const _pairing = CloudChatPairing(url: _base, token: _token, workspaceId: 12, workspaceName: 'Acme Hosting', userId: 34, userName: 'Ann');

Map<String, dynamic> _listJson({String filter = 'waiting'}) => {
      'status': 'success',
      'filter': filter,
      'counts': {'ai': 4, 'waiting': 1, 'staff': 2, 'closed': 30},
      'chats': [
        {'id': 901, 'name': null, 'status': 'waiting', 'last': 'Where is my order?', 'at': '2026-12-15T10:04:11+00:00', 'bubble': 'Acme website', 'assigned_user_id': null, 'unread': true},
        {'id': 902, 'name': 'Bo', 'status': 'staff', 'last': 'Thanks', 'at': '2026-12-15T10:00:00+00:00', 'bubble': 'Acme website', 'assigned_user_id': 34, 'unread': false},
      ],
    };

Map<String, dynamic> _chatJson({String status = 'staff', bool verified = false, List<Map<String, dynamic>>? extra}) => {
      'status': 'success',
      'chat': {
        'id': 901, 'name': 'Ann Visitor', 'email': 'ann@example.test', 'page_url': 'https://acme.test/pricing',
        'status': status, 'test': false, 'bubble': 'Acme website', 'assignee': 'Ann', 'verified': verified,
        'messages': [
          {'id': 1, 'author': 'visitor', 'body': 'Where is my order?\nIt is late.', 'at': '2026-12-15T10:04:11+00:00', 'by': null, 'model': null, 'cost': 0},
          {'id': 2, 'author': 'ai', 'body': 'Let me check.', 'at': '2026-12-15T10:04:12+00:00', 'by': null, 'model': 'haiku', 'cost': 0.001},
          {'id': 3, 'author': 'system', 'body': 'Ann joined the chat', 'at': '2026-12-15T10:05:00+00:00', 'by': null, 'model': null, 'cost': 0},
          {'id': 4, 'author': 'staff', 'body': "Hi, I'm looking now.", 'at': '2026-12-15T10:05:10+00:00', 'by': 'Ann', 'model': null, 'cost': 0},
          ...?extra,
        ],
      },
    };

http.Response _json(Object body, [int status = 200, Map<String, String> headers = const {}]) =>
    http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json', ...headers});

http.Response _error(int status, String code, [Map<String, String> headers = const {}]) =>
    _json({'status': 'error', 'code': code, 'message': 'Refused: $code.'}, status, headers);

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('pairing codes', () {
    test('a scanned QR gives its Cloud address and code', () {
      final p = CloudChatApi.parsePairing('{"type":"sahdev-chat-pair","v":1,"url":"https://sahdev.app/","code":"ABCD-EFGH-JKLM"}');
      expect(p?.url, 'https://sahdev.app');
      expect(p?.code, 'ABCD-EFGH-JKLM');
    });

    test('a typed code uses sahdev.app and ignores case, spaces and dashes', () {
      final p = CloudChatApi.parsePairing(' abcd-efgh jklm ');
      expect(p?.url, CloudChatApi.defaultUrl);
      expect(p?.code, 'ABCDEFGHJKLM');
    });

    test('a WHMCS QR, plain http, a short code or letters Cloud never uses are refused', () {
      expect(CloudChatApi.parsePairing('{"type":"sahdev-mobile","url":"https://x.test","code":"ABCDEFGHJKLM"}'), isNull);
      expect(CloudChatApi.parsePairing('{"type":"sahdev-chat-pair","url":"http://sahdev.app","code":"ABCDEFGHJKLM"}'), isNull);
      expect(CloudChatApi.parsePairing('ABCD-EFGH'), isNull);
      expect(CloudChatApi.parsePairing('ABCD-EFGH-JKL0'), isNull); // 0 is not in Cloud's alphabet
    });
  });

  group('API client', () {
    test('pair sends the code, name and push address, with no token anywhere', () async {
      late http.Request seen;
      final api = CloudChatApi(baseUrl: _base, client: MockClient((req) async {
        seen = req;
        return _json({
          'status': 'success', 'token': 'sdca_new', 'workspace': {'id': 12, 'name': 'Acme Hosting'},
          'user': {'id': 34, 'name': 'Ann', 'email': 'ann@acme.test', 'role': 'tenant_staff'}, 'products': ['chat'],
          'device': {'id': 56, 'name': 'phone', 'push': true},
        }, 201);
      }));
      final p = await api.pair(code: 'ABCD-EFGH-JKLM', deviceName: 'phone', fcmToken: 'fid_22_characters_xxxx');
      expect(seen.method, 'POST');
      expect(seen.url.toString(), '$_base/api/chat-app/v1/pair');
      expect(seen.headers['Authorization'], isNull);
      expect(seen.headers['Accept'], 'application/json');
      expect(jsonDecode(seen.body), {'code': 'ABCD-EFGH-JKLM', 'device_name': 'phone', 'fcm_token': 'fid_22_characters_xxxx'});
      expect(p.token, 'sdca_new');
      expect(p.workspaceId, 12);
      expect(p.userId, 34);
    });

    test('lists, opens and acts on chats with the token in the header only', () async {
      final calls = <http.Request>[];
      final api = _pairing.api(client: MockClient((req) async {
        calls.add(req);
        if (req.url.path.endsWith('/chats')) return _json(_listJson(filter: req.url.queryParameters['filter']!));
        return _json(_chatJson());
      }));

      final list = await api.chats(filter: 'staff');
      expect(calls.last.url.query, 'filter=staff&test=0');
      expect(list.counts['closed'], 30);
      expect(list.chats.first.name, isNull);
      expect(list.chats.first.unread, isTrue);
      expect(list.chats[1].assignedUserId, 34);

      final chat = await api.chat(901);
      expect(calls.last.url.path, '/api/chat-app/v1/chats/901');
      expect(chat.messages.map((m) => m.author), ['visitor', 'ai', 'system', 'staff']);
      expect(chat.messages.first.body, 'Where is my order?\nIt is late.');
      expect(chat.messages[1].model, 'haiku');
      expect(chat.messages[3].by, 'Ann');

      await api.act(901, 'reply', body: 'On its way & "soon"');
      expect(calls.last.method, 'POST');
      expect(calls.last.url.path, '/api/chat-app/v1/chats/901/reply');
      expect(jsonDecode(calls.last.body), {'body': 'On its way & "soon"'});

      for (final c in calls) {
        expect(c.headers['Authorization'], 'Bearer $_token');
        expect(c.url.toString(), isNot(contains(_token)));
      }
    });

    test('push address and sign-out', () async {
      final calls = <http.Request>[];
      final api = _pairing.api(client: MockClient((req) async {
        calls.add(req);
        return req.method == 'PUT' ? _json({'status': 'success', 'push': false}) : _json({'status': 'success'});
      }));
      expect(await api.setPush(null), isFalse);
      expect(calls.last.method, 'PUT');
      expect(calls.last.url.path, '/api/chat-app/v1/device/push');
      expect(jsonDecode(calls.last.body), {'fcm_token': null}); // the field must be present
      await api.signOut();
      expect(calls.last.method, 'DELETE');
      expect(calls.last.url.path, '/api/chat-app/v1/device');
    });

    test('refusals carry status, code and Retry-After; any 401 means signed out', () async {
      Future<CloudChatError> fails(http.Response res) async {
        final api = _pairing.api(client: MockClient((_) async => res));
        try {
          await api.me();
        } on CloudChatError catch (e) {
          return e;
        }
        fail('expected a refusal');
      }

      final dead = await fails(_error(401, 'workspace_inactive'));
      expect(dead.signedOut, isTrue);
      expect(dead.message, 'Refused: workspace_inactive.');
      final slow = await fails(_error(429, 'rate_limited', {'retry-after': '17'}));
      expect(slow.signedOut, isFalse);
      expect(slow.retryAfter, 17);
      final html = await fails(http.Response('<html>Bad gateway</html>', 502));
      expect(html.code, 'http_502');
    });

    test('no connection is a refusal with code network', () async {
      final api = _pairing.api(client: MockClient((_) async => throw http.ClientException('offline')));
      expect(() => api.me(), throwsA(isA<CloudChatError>().having((e) => e.code, 'code', 'network')));
    });
  });

  group('pairing store', () {
    setUp(() {
      SharedPreferences.setMockInitialValues({});
      FlutterSecureStorage.setMockInitialValues({});
    });

    test('keeps the pairing in the Keystore only, and forgets it on clear', () async {
      expect(await CloudChatStore.read(), isNull);
      await CloudChatStore.write(_pairing);
      await CloudChatStore.setLastMode('chat');

      final back = await CloudChatStore.read();
      expect(back?.token, _token);
      expect(back?.url, _base);
      expect(back?.workspaceId, 12);
      expect(back?.workspaceName, 'Acme Hosting');
      expect(back?.userId, 34);

      final prefs = await SharedPreferences.getInstance();
      for (final k in prefs.getKeys()) {
        expect('${prefs.get(k)}', isNot(contains(_token)));
      }

      await CloudChatStore.clear();
      expect(await CloudChatStore.read(), isNull);
      expect(await CloudChatStore.lastMode(), 'whmcs');
    });

    test('a broken saved value reads as not paired', () async {
      FlutterSecureStorage.setMockInitialValues({'cloud_chat_pairing': '{"url":"https://sahdev.app"}'});
      expect(await CloudChatStore.read(), isNull);
    });
  });

  group('screen state', () {
    test('the list loads a tab with counts, switches tabs and sums All', () async {
      final asked = <String>[];
      final s = CloudChatListState(_pairing.api(client: MockClient((req) async {
        asked.add(req.url.queryParameters['filter']!);
        return _json(_listJson(filter: req.url.queryParameters['filter']!));
      })));
      await s.refresh();
      expect(s.loaded, isTrue);
      expect(s.chats, hasLength(2));
      expect(s.count('waiting'), 1);
      expect(s.count('all'), 37);
      await s.setFilter('closed');
      expect(asked, ['waiting', 'closed']);
      expect(s.filter, 'closed');
      s.dispose();
    });

    test('a 401 signs the list out and stops; a 429 keeps the chats and says wait', () async {
      var answer = _json(_listJson());
      final s = CloudChatListState(_pairing.api(client: MockClient((_) async => answer)));
      await s.refresh();
      answer = _error(429, 'rate_limited', {'retry-after': '30'});
      await s.refresh();
      expect(s.chats, hasLength(2));
      expect(s.error, contains('30 s'));
      answer = _error(401, 'token_invalid');
      await s.refresh();
      expect(s.signedOut, isTrue);
      answer = _json(_listJson());
      await s.refresh(); // nothing after sign-out
      expect(s.signedOut, isTrue);
      s.dispose();
    });

    test('the thread loads, replies and acts; 404 means gone', () async {
      final calls = <String>[];
      var status = 'waiting';
      final s = CloudChatThreadState(
        _pairing.api(client: MockClient((req) async {
          calls.add('${req.method} ${req.url.path}');
          if (req.url.path.endsWith('/take') || req.url.path.endsWith('/reply')) status = 'staff';
          if (req.url.path.endsWith('/release')) status = 'ai';
          if (req.url.path.endsWith('/999')) return _error(404, 'not_found');
          return _json(_chatJson(status: status));
        })),
        901,
      );
      await s.load();
      expect(s.chat?.status, 'waiting');
      expect(await s.act('reply', body: 'Hello'), isTrue);
      expect(s.chat?.status, 'staff');
      expect(await s.act('release'), isTrue);
      expect(s.chat?.status, 'ai');
      expect(calls, ['GET /api/chat-app/v1/chats/901', 'POST /api/chat-app/v1/chats/901/reply', 'POST /api/chat-app/v1/chats/901/release']);
      s.dispose();

      final gone = CloudChatThreadState(_pairing.api(client: MockClient((_) async => _error(404, 'not_found'))), 999);
      await gone.load();
      expect(gone.notFound, isTrue);
      gone.dispose();
    });

    test('Cloud pushes use the summons and chat message switches', () {
      expect(NotificationPrefs.kindOf({'event': 'cloud_chat', 'kind': 'waiting'}), 'summons');
      expect(NotificationPrefs.kindOf({'event': 'cloud_chat', 'kind': 'message'}), 'chat_messages');
      expect(NotificationPrefs.kindOf({'event_type': 'summon'}), 'summons');
    });
  });

  group('screens', () {
    Widget app(Widget home) => MaterialApp(theme: ThemeConfig.lightTheme, home: home);

    testWidgets('the list shows tabs with counts, unread marks and whose chat it is', (tester) async {
      final api = _pairing.api(client: MockClient((req) async => _json(_listJson())));
      await tester.pumpWidget(app(CloudChatListScreen(pairing: _pairing, api: api)));
      await tester.pump();
      await tester.pump();
      expect(find.text('Acme Hosting'), findsOneWidget);
      expect(find.text('Visitor'), findsOneWidget); // no name given
      expect(find.text('Where is my order?'), findsOneWidget);
      expect(find.byKey(const Key('unread-901')), findsOneWidget);
      expect(find.byKey(const Key('unread-902')), findsNothing);
      expect(find.text('Yours'), findsOneWidget);
      await tester.pumpWidget(const SizedBox()); // stops polling
    });

    testWidgets('the thread shows every kind of line, Verified, and sends a reply', (tester) async {
      String? sent;
      final api = _pairing.api(client: MockClient((req) async {
        if (req.method == 'POST') sent = jsonDecode(req.body)['body'];
        return _json(_chatJson(verified: true, extra: [
          {'id': 5, 'author': 'lookup', 'body': 'Order 77: shipped', 'at': '2026-12-15T10:05:20+00:00', 'by': null, 'model': null, 'cost': 0},
        ]));
      }));
      await tester.pumpWidget(app(CloudChatThreadScreen(pairing: _pairing, chatId: 901, api: api)));
      await tester.pump();
      await tester.pump();
      for (final k in ['line-visitor-1', 'line-ai-2', 'line-system-3', 'line-staff-4', 'line-lookup-5']) {
        expect(find.byKey(Key(k)), findsOneWidget, reason: k);
      }
      expect(find.byKey(const Key('cloud-verified')), findsOneWidget);
      expect(find.textContaining('AI · haiku'), findsOneWidget);
      expect(find.text('Lookup'), findsOneWidget);

      await tester.enterText(find.byKey(const Key('cloud-reply')), 'On its way');
      await tester.tap(find.byKey(const Key('cloud-send')));
      await tester.pump();
      await tester.pump();
      expect(sent, 'On its way');
      expect(find.text('On its way'), findsNothing); // the box is cleared after Cloud took it
      await tester.pumpWidget(const SizedBox());
    });

    testWidgets('a typed code pairs and saves the token; a used code asks for a new one', (tester) async {
      SharedPreferences.setMockInitialValues({});
      FlutterSecureStorage.setMockInitialValues({});
      var used = true;
      final client = MockClient((req) async => used
          ? _error(409, 'pair_code_used')
          : _json({'status': 'success', 'token': 'sdca_new', 'workspace': {'id': 12, 'name': 'Acme Hosting'}, 'user': {'id': 34, 'name': 'Ann'}}, 201));
      await tester.pumpWidget(app(CloudChatPairScreen(client: client)));

      await tester.enterText(find.byKey(const Key('cloud-chat-code')), 'abcd-efgh-jklm');
      await tester.tap(find.byKey(const Key('cloud-chat-pair')));
      await tester.pump();
      await tester.pump();
      expect(find.textContaining('Show a new code'), findsOneWidget);
      expect(await CloudChatStore.read(), isNull);

      used = false;
      await tester.tap(find.byKey(const Key('cloud-chat-pair')));
      await tester.pump();
      await tester.pump();
      expect((await CloudChatStore.read())?.token, 'sdca_new');
      expect(await CloudChatStore.lastMode(), 'chat');
      expect(find.byType(CloudChatListScreen), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    });

    testWidgets('an unverified chat says so and offers Take over', (tester) async {
      final api = _pairing.api(client: MockClient((_) async => _json(_chatJson(status: 'waiting'))));
      await tester.pumpWidget(app(CloudChatThreadScreen(pairing: _pairing, chatId: 901, api: api)));
      await tester.pump();
      await tester.pump();
      expect(find.byKey(const Key('cloud-not-verified')), findsOneWidget);
      expect(find.byKey(const Key('cloud-take')), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    });
  });
}
