import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_api.dart';
import 'package:sahdev_mobile/features/cloud_chat/cloud_chat_state.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/providers/chat_provider.dart';
import 'package:sahdev_mobile/providers/ticket_provider.dart';
import 'package:sahdev_mobile/screens/chat_screen.dart';
import 'package:sahdev_mobile/screens/ticket_detail_screen.dart';
import 'package:sahdev_mobile/services/picture_draft.dart';
import 'package:shared_preferences/shared_preferences.dart';

// 2.2.44: the live chat box keeps its keyboard when saved replies show, and pictures go with a chat message,
// a ticket reply and a Sahdev Chat reply.

/// A real 1x1 PNG.
final png = base64Decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

class _Auth extends AuthProvider {
  @override
  String? get baseUrl => 'https://billing.example.com';
  @override
  String? get token => 'staff-token';
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  late List<http.Request> sent;
  late bool canSendImages;
  late bool refuse;
  late bool missing;

  String action(http.Request r) => r.url.queryParameters['action'] ?? r.bodyFields['action'] ?? '';

  Future<http.Response> answer(http.Request r) async {
    sent.add(r);
    final Map<String, dynamic> body = switch (action(r)) {
      'mobile_chat_history' => {'status': 'success', 'session_status': 'taken_over', 'can_send_images': canSendImages, 'messages': []},
      'mobile_canned_responses' => {
          'status': 'success',
          'responses': [
            {'id': 3, 'title': 'Welcome', 'shortcut': '/hi', 'content': 'Hello, how can I help?'},
          ],
        },
      'mobile_send' when refuse => {'status': 'error', 'message': 'This chat has the most pictures for today (40).'},
      'mobile_send' => {'status': 'success', 'message': {'id': 9, 'session_id': 1, 'sender_type': 'staff', 'text': 'x', 'images': ['aabbccdd']}},
      'mobile_ticket_detail' => {
          'status': 'success',
          'can_send_images': canSendImages,
          'ticket': {'id': 5, 'tid': 'ABC-1', 'subject': 'Site down', 'status': 'Open'},
          'thread': [
            {'id': 0, 'type': 'client', 'sender_name': 'Asha', 'message': 'See the picture', 'is_staff': false, 'is_note': false, 'images': ['t5-0']},
          ],
        },
      'mobile_ticket_image' => {'status': 'success', 'type': 'image/png', 'data': base64Encode(png)},
      'mobile_ticket_reply' when refuse => {'status': 'error', 'message': 'A picture is too big: at most 4 MB each.'},
      'mobile_ticket_reply' => {'status': 'success', 'message_id': 12, 'images': missing ? [] : ['r12-0'], if (missing) 'pictures_missing': true},
      _ => {'status': 'error', 'message': 'No sample for ${action(r)}'},
    };
    return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json'});
  }

  // The app's own fonts: the test font is twice as wide, so rows would overflow that fit on a phone.
  setUpAll(() async {
    for (final (family, files) in const [
      ('Inter', ['Inter-Regular', 'Inter-Medium', 'Inter-SemiBold', 'Inter-Bold']),
      ('GeistMono', ['GeistMono-Regular', 'GeistMono-Medium']),
    ]) {
      final loader = FontLoader(family);
      for (final f in files) {
        loader.addFont(File('assets/fonts/$f.ttf').readAsBytes().then((b) => ByteData.sublistView(b)));
      }
      await loader.load();
    }
  });

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    sent = [];
    canSendImages = true;
    refuse = false;
    missing = false;
    PictureDraft.override = (_, room) async => [png];
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    for (final ch in ['vibration', 'com.sahdev.ai/system', 'xyz.luan/audioplayers', 'xyz.luan/audioplayers.global', 'dexterous.com/flutter/local_notifications']) {
      messenger.setMockMethodCallHandler(MethodChannel(ch), (_) async => null);
    }
  });
  tearDown(() => PictureDraft.override = null);

  Future<void> pump(WidgetTester t, Widget screen) async {
    t.view.physicalSize = const Size(1080, 2340); // Galaxy S24
    t.view.devicePixelRatio = 3;
    addTearDown(t.view.reset);
    final (chat, ticket) = http.runWithClient(() => (ChatProvider(), TicketProvider()), () => MockClient(answer));
    await t.pumpWidget(MultiProvider(
      providers: [
        ChangeNotifierProvider<AuthProvider>(create: (_) => _Auth()),
        ChangeNotifierProvider.value(value: chat),
        ChangeNotifierProvider.value(value: ticket),
      ],
      child: MaterialApp(theme: ThemeConfig.lightTheme, home: screen),
    ));
    await t.pump(const Duration(milliseconds: 100));
    await t.pump(const Duration(milliseconds: 400));
  }

  /// Ends the chat poll and the timers a screen started.
  Future<void> close(WidgetTester t) async {
    await t.pumpWidget(const SizedBox());
    await t.pump(const Duration(seconds: 5));
  }

  Future<void> addPicture(WidgetTester t, String button) async {
    await t.tap(find.byKey(Key(button)));
    await t.pump(const Duration(milliseconds: 100));
    await t.pump(const Duration(milliseconds: 500));
    await t.tap(find.byKey(const Key('picture-gallery')));
    await t.pump(const Duration(milliseconds: 100));
    await t.pump(const Duration(milliseconds: 500));
  }

  const chatScreen = ChatScreen(sessionId: 1, sessionUuid: 'u1', clientName: 'Asha Rao', initialTakenOver: true);

  FocusNode boxFocus(WidgetTester t) => t.widget<EditableText>(find.descendant(of: find.byKey(const Key('chat-input')), matching: find.byType(EditableText))).focusNode;

  testWidgets('live chat: typing / shows saved replies and the keyboard stays, also after one is chosen', (t) async {
    await pump(t, chatScreen);
    await t.showKeyboard(find.byKey(const Key('chat-input')));
    final box = t.state(find.byType(EditableText));
    t.testTextInput.enterText('/');
    await t.pump();
    await t.pump(const Duration(milliseconds: 300));
    expect(find.text('Welcome'), findsOneWidget);
    expect(t.state(find.byType(EditableText)), same(box), reason: 'the box is not built anew');
    expect(boxFocus(t).hasFocus, isTrue);
    expect(t.testTextInput.isVisible, isTrue);

    await t.tap(find.text('Welcome'));
    await t.pump(const Duration(milliseconds: 300));
    expect(find.text('Hello, how can I help?'), findsOneWidget);
    expect(find.text('Welcome'), findsNothing);
    expect(boxFocus(t).hasFocus, isTrue);
    expect(t.testTextInput.isVisible, isTrue);
    await close(t);
  });

  testWidgets('live chat: a reply chosen in the Saved replies sheet brings the keyboard up', (t) async {
    await pump(t, chatScreen);
    await t.tap(find.byTooltip('Saved replies'));
    await t.pump(const Duration(milliseconds: 100));
    await t.pump(const Duration(milliseconds: 500));
    await t.tap(find.text('Welcome'));
    await t.pump(const Duration(milliseconds: 100));
    await t.pump(const Duration(milliseconds: 500));
    expect(boxFocus(t).hasFocus, isTrue);
    expect(t.testTextInput.isVisible, isTrue);
    await close(t);
  });

  testWidgets('live chat: a picture alone is sent; a refused one comes back with the reason', (t) async {
    refuse = true;
    await pump(t, chatScreen);
    await addPicture(t, 'chat-add-picture');
    expect(find.byKey(const Key('picture-remove-0')), findsOneWidget);
    await t.tap(find.byTooltip('Send'));
    await t.pump(const Duration(milliseconds: 300));
    expect(find.textContaining('most pictures for today'), findsOneWidget);
    expect(find.byKey(const Key('picture-remove-0')), findsOneWidget);

    refuse = false;
    await t.tap(find.byTooltip('Send'));
    await t.pump(const Duration(milliseconds: 300));
    final post = sent.lastWhere((r) => action(r) == 'mobile_send');
    expect(jsonDecode(post.bodyFields['images']!), ['data:image/png;base64,${base64Encode(png)}']);
    expect(find.byKey(const Key('picture-remove-0')), findsNothing);
    await close(t);
  });

  testWidgets('live chat: no picture button when the connector does not offer it', (t) async {
    canSendImages = false;
    await pump(t, chatScreen);
    expect(find.byKey(const Key('chat-add-picture')), findsNothing);
    await close(t);
  });

  testWidgets('ticket: shows the client\'s picture, and a reply takes one', (t) async {
    await pump(t, const TicketDetailScreen(ticketId: 5));
    expect(sent.where((r) => action(r) == 'mobile_ticket_image').single.url.queryParameters['i'], 't5-0');
    await addPicture(t, 'ticket-add-picture');
    refuse = true;
    await t.tap(find.byTooltip('Send reply'));
    await t.pump(const Duration(milliseconds: 300));
    expect(find.textContaining('too big'), findsOneWidget, reason: 'the server\'s reason is shown');
    expect(find.byKey(const Key('picture-remove-0')), findsOneWidget);

    refuse = false;
    missing = true;
    await t.pump(const Duration(seconds: 6));
    await t.tap(find.byTooltip('Send reply'));
    await t.pump(const Duration(milliseconds: 300));
    final post = sent.lastWhere((r) => action(r) == 'mobile_ticket_reply');
    expect(jsonDecode(post.bodyFields['images']!), hasLength(1));
    expect(find.byKey(const Key('picture-remove-0')), findsNothing);
    await t.pump(const Duration(seconds: 1));
    expect(find.textContaining('Sent without the pictures'), findsOneWidget);
    await close(t);
  });

  test('a message takes 3 real pictures and at most 5 MB', () async {
    final d = PictureDraft();
    expect(d.add([Uint8List.fromList(utf8.encode('<?php'))]), contains('Only pictures'));
    expect(d.isEmpty, isTrue);
    expect(d.add([png, png, png, png]), contains('at most 3'));
    expect(d.items, hasLength(3));
    expect(d.take(), hasLength(3));
    final big = Uint8List(3 * 1024 * 1024)..setAll(0, const [0xFF, 0xD8, 0xFF]);
    expect(d.add([big, big]), contains('too big'));
    expect(d.items, hasLength(1));
    PictureDraft.override = (_, __) async => throw PlatformException(code: 'camera_access_denied');
    expect(await d.pick(ImageSource.camera), contains('may not use the camera'));
  });

  test('Sahdev Chat: a picture goes as a file with the token in the header, and only https links are shown', () async {
    http.BaseRequest? got;
    String body = '';
    final api = CloudChatApi(
      baseUrl: 'https://sahdev.app',
      token: 'device-token',
      client: MockClient.streaming((r, stream) async {
        got = r;
        body = latin1.decode(await stream.toBytes());
        return http.StreamedResponse(
            Stream.value(utf8.encode(jsonEncode({
              'chat': {
                'id': 901,
                'status': 'staff',
                'messages': [
                  {'id': 4, 'author': 'staff', 'body': '[photo]', 'file': {'image': true, 'url': 'https://sahdev.app/api/chat/file/4?signature=x'}},
                  {'id': 5, 'author': 'visitor', 'body': '[photo]', 'file': {'image': true, 'url': 'http://evil.example/x.png'}},
                  {'id': 6, 'author': 'visitor', 'body': '[file]', 'file': {'image': false, 'url': 'https://sahdev.app/api/chat/file/6'}},
                ],
              },
            }))),
            200);
      }),
    );
    final s = CloudChatThreadState(api, 901);
    expect(await s.sendPicture(png), isTrue);
    expect(got!.url.toString(), 'https://sahdev.app/api/chat-app/v1/chats/901/file');
    expect(got!.headers['Authorization'], 'Bearer device-token');
    expect(body, allOf(contains('name="file"; filename="picture.png"'), contains('content-type: image/png')));
    expect(s.chat!.messages.map((m) => m.picture != null), [true, false, false]);
    s.dispose();
  });
}
