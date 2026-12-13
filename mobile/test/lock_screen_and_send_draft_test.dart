import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/providers/theme_provider.dart';
import 'package:sahdev_mobile/screens/notification_settings_screen.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/services/notification_prefs.dart';
import 'package:sahdev_mobile/services/notification_service.dart';
import 'package:sahdev_mobile/services/quick_send.dart';

/// Settings › Notifications › "Hide details on lock screen" and "Show Send draft button" (both off by default),
/// the alerts they change, and Send draft's 10 s with Undo before mobile_autopilot_send.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final shown = <Map<String, dynamic>>[];

  setUp(() {
    AndroidFlutterLocalNotificationsPlugin.registerWith();
    SharedPreferences.setMockInitialValues({});
    NotificationService.hideOnLockScreen = false;
    shown.clear();
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    for (final ch in ['xyz.luan/audioplayers', 'xyz.luan/audioplayers.global', 'vibration', 'plugins.flutter.io/path_provider']) {
      messenger.setMockMethodCallHandler(MethodChannel(ch), (_) async => 1);
    }
    messenger.setMockMethodCallHandler(const MethodChannel('dexterous.com/flutter/local_notifications'), (call) async {
      if (call.method == 'show') shown.add(Map<String, dynamic>.from(call.arguments as Map));
      return call.method == 'getNotificationChannels' ? <Object>[] : true;
    });
    messenger.setMockMethodCallHandler(const MethodChannel('com.sahdev.ai/system'), (call) async => call.method == 'quietMode' ? 'normal' : true);
  });

  Map<String, dynamic> android(Map<String, dynamic> call) => Map<String, dynamic>.from(call['platformSpecifics'] as Map);

  group('settings', () {
    test('both are off by default, synced to WHMCS, and gate the draft alert', () async {
      expect(await NotificationPrefs.isOn(NotificationPrefs.sendDraft), isFalse);
      expect(await NotificationPrefs.isOn(NotificationPrefs.hideOnLockScreen), isFalse);
      final draftPush = {'event_type': 'ticket', 'action_type': 'draft', 'department_id': '2'};
      expect(NotificationPrefs.kindOf(draftPush), 'autopilot_drafts');
      expect(await NotificationPrefs.wants(draftPush), isFalse, reason: 'no draft alerts until Send draft is on');
      expect(await NotificationPrefs.wants({'event_type': 'ticket', 'action_type': 'reply'}), isTrue);

      await NotificationPrefs.setOn(NotificationPrefs.sendDraft, true);
      await NotificationPrefs.setOn(NotificationPrefs.hideOnLockScreen, true);
      expect(await NotificationPrefs.wants(draftPush), isTrue);
      final payload = await NotificationPrefs.payload();
      expect(payload['autopilot_drafts'], isTrue);
      expect(payload['hide_on_lock_screen'], isTrue);
    });

    testWidgets('the two switches', (tester) async {
      tester.view.physicalSize = const Size(1080, 3200);
      tester.view.devicePixelRatio = 1.0;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(MultiProvider(
        providers: [
          ChangeNotifierProvider<AuthProvider>(create: (_) => AuthProvider()),
          ChangeNotifierProvider<ThemeProvider>(create: (_) => ThemeProvider()),
        ],
        child: Consumer<ThemeProvider>(builder: (_, t, __) => MaterialApp(theme: t.lightTheme, home: const NotificationSettingsScreen())),
      ));
      await tester.pumpAndSettle();

      SwitchListTile tile(String key) => tester.widget<SwitchListTile>(find.byKey(Key(key)));
      expect(find.text('Hide details on lock screen'), findsOneWidget);
      expect(find.text('Show Send draft button'), findsOneWidget);
      expect(tile('notify-hide-on-lock-screen').value, isFalse);
      expect(tile('notify-send-draft').value, isFalse);

      await tester.tap(find.byKey(const Key('notify-hide-on-lock-screen')));
      await tester.tap(find.byKey(const Key('notify-send-draft')));
      await tester.pumpAndSettle();
      final prefs = await SharedPreferences.getInstance();
      expect(prefs.getBool('notify_hide_on_lock_screen'), isTrue);
      expect(prefs.getBool('notify_autopilot_drafts'), isTrue);
      expect(NotificationService.hideOnLockScreen, isTrue, reason: 'applies to the next alert at once');
    });
  });

  group('alerts', () {
    test('with the switch on, alerts name only their kind', () async {
      bool leaks(Map<String, dynamic> call) => jsonEncode({...call, 'payload': null}).contains(RegExp('Sam|Site down|web1|Hi there'));

      await NotificationService().showTicketNotification(ticketId: 5, subject: 'Site down', actionType: 'reply', clientName: 'Sam');
      expect((shown.last['title'], shown.last['body']), ('Sam replied', 'Site down'), reason: 'off: as before');

      NotificationService.hideOnLockScreen = true;
      await NotificationService().showTicketNotification(ticketId: 5, subject: 'Site down', actionType: 'reply', clientName: 'Sam');
      expect((shown.last['title'], shown.last['body']), ('Customer replied', 'Open Sahdev to read it.'));
      expect(leaks(shown.last), isFalse, reason: 'not in the expanded text or the summary either');
      expect(android(shown.last)['visibility'], isNull, reason: 'visibility stays the default');
      expect((jsonDecode(shown.last['payload'] as String) as Map)['ticket_id'], 5, reason: 'a tap still opens the ticket');

      await NotificationService().showTicketNotification(ticketId: 6, subject: 'Site down', actionType: 'opened', clientName: 'Sam');
      expect(shown.last['title'], 'New ticket');
      await NotificationService().showNewMessageNotification(sessionId: 9, senderName: 'Sam', messageText: 'Hi there');
      expect(shown.last['title'], 'New chat');
      expect(leaks(shown.last), isFalse);
      await NotificationService().showIncidentNotification(title: 'Server down', body: 'web1', data: {'incident_id': '3', 'kind': 'opened'});
      expect(shown.last['title'], 'Incident alert');
      expect(leaks(shown.last), isFalse);
      expect(android(shown.last)['channelId'], isNotNull, reason: 'incidents keep their ringing channel');
    });

    test('a draft alert shows the draft with Send draft and Open', () async {
      await NotificationService().showTicketNotification(
          ticketId: 5, tid: 'ABC-1', subject: 'Site down', actionType: 'draft', draftNoteId: 77, draftText: 'Hi Sam, fixed.', revision: 'r1');
      final call = shown.last;
      expect(call['title'], 'Autopilot draft ready on #ABC-1');
      expect(call['body'], 'Hi Sam, fixed.');
      final actions = [for (final a in android(call)['actions'] as List) Map<String, dynamic>.from(a as Map)];
      expect([for (final a in actions) a['id']], ['send_draft', 'open']);
      expect(actions.every((a) => a['showsUserInterface'] == true), isTrue, reason: 'opening the app asks for the phone to be unlocked');
      final payload = jsonDecode(call['payload'] as String) as Map;
      expect(payload['draft_note_id'], 77);
      expect(payload['revision'], 'r1');

      await NotificationService().showTicketNotification(ticketId: 6, subject: 'Hello', actionType: 'opened');
      expect(android(shown.last)['actions'], isNull, reason: 'no draft, no buttons');
    });
  });

  group('Send draft', () {
    final requests = <http.Request>[];
    final statuses = <String>[];
    late http.Response Function(http.Request) reply;

    setUp(() {
      requests.clear();
      statuses.clear();
      reply = (_) => http.Response(jsonEncode({'status': 'success'}), 200);
      QuickSend.api = ApiService(client: MockClient((r) async {
        requests.add(r);
        return reply(r);
      }));
      QuickSend.credentials = () async => ('https://billing.example.com', 'tok');
      QuickSend.show = (data, text, {bool undo = false}) async => statuses.add('$text${undo ? ' [Undo]' : ''}');
      QuickSend.delay = const Duration(milliseconds: 50);
      QuickSend.unlock = () async => true;
    });

    String actionOf(http.Request r) => r.bodyFields['action'] ?? r.url.queryParameters['action'] ?? '';

    test('the draft text is fetched only with the setting on and details allowed', () async {
      final data = {'ticket_id': '5', 'draft_note_id': '77'};
      expect(await QuickSend.draftFor(5, data), isNull, reason: 'setting off');

      await NotificationPrefs.setOn(NotificationPrefs.sendDraft, true);
      reply = (_) => http.Response(jsonEncode({'status': 'success', 'body': 'Hi & "thanks"', 'revision': 'r1'}), 200);
      final draft = await QuickSend.draftFor(5, data);
      expect((draft?.noteId, draft?.text, draft?.revision), (77, 'Hi & "thanks"', 'r1'));
      expect(actionOf(requests.single), 'mobile_autopilot_draft');

      reply = (_) => http.Response(jsonEncode({'status': 'error', 'error_code': 'not_found', 'message': 'gone'}), 200);
      expect(await QuickSend.draftFor(5, data), isNull, reason: 'a removed draft gets no button');

      await NotificationPrefs.setOn(NotificationPrefs.hideOnLockScreen, true);
      requests.clear();
      final hidden = await QuickSend.draftFor(5, data);
      expect((hidden?.noteId, hidden?.text), (77, null));
      expect(requests, isEmpty, reason: 'privacy on: the text is not fetched');
    });

    test('waits with Undo, then sends that draft', () async {
      final data = {'ticket_id': '5', 'tid': 'ABC-1', 'draft_note_id': 77, 'revision': 'r1'};
      await QuickSend.start(data);
      expect(statuses.single, contains('[Undo]'));
      expect(requests, isEmpty, reason: 'nothing goes to WHMCS during the wait');
      await Future<void>.delayed(const Duration(milliseconds: 120));
      expect(actionOf(requests.single), 'mobile_autopilot_send');
      expect(requests.single.bodyFields['ticket_id'], '5');
      expect(requests.single.bodyFields['note_id'], '77');
      expect(requests.single.bodyFields['revision'], 'r1');
      expect(statuses.last, 'Reply sent.');
    });

    test('a failed app-lock unlock sends nothing', () async {
      QuickSend.unlock = () async => false;
      await QuickSend.start({'ticket_id': '7', 'draft_note_id': 79});
      await Future<void>.delayed(const Duration(milliseconds: 120));
      expect(requests, isEmpty);
      expect(statuses, isEmpty);
      expect(QuickSend.isPending(7), isFalse);
    });

    test('Undo sends nothing', () async {
      final data = {'ticket_id': '6', 'draft_note_id': 78};
      QuickSend.onAction(NotificationService.sendDraftAction, jsonEncode(data));
      await Future<void>.delayed(Duration.zero);
      QuickSend.onAction(NotificationService.undoSendAction, jsonEncode(data));
      await Future<void>.delayed(const Duration(milliseconds: 120));
      expect(requests, isEmpty);
      expect(statuses.last, 'Not sent. The draft is still on the ticket.');
      expect(QuickSend.isPending(6), isFalse);
    });

    test('ticket_changed and other refusals are worded for the alert', () async {
      reply = (_) => http.Response(jsonEncode({'status': 'error', 'error_code': 'ticket_changed', 'message': 'Ticket changed, open to review.'}), 200);
      expect(await QuickSend.send({'ticket_id': '5', 'draft_note_id': 77}), 'Ticket changed, open to review.');
      reply = (_) => http.Response(jsonEncode({'status': 'error', 'error_code': 'not_found', 'message': 'gone'}), 200);
      expect(await QuickSend.send({'ticket_id': '5', 'draft_note_id': 77}), 'The draft is no longer on the ticket. Open to review.');
    });
  });
}
