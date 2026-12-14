import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sahdev_mobile/config/app_info.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/screens/notification_settings_screen.dart';
import 'package:sahdev_mobile/services/audio_service.dart';
import 'package:sahdev_mobile/services/incident_sounds.dart';
import 'package:sahdev_mobile/services/notification_prefs.dart';

/// Settings › Notifications › Incident alerts (app 2.2.9): on/off, sound and beeps per kind of incident alert.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  String? quiet = 'normal';
  final systemCalls = <String>[];

  setUp(() async {
    AndroidFlutterLocalNotificationsPlugin.registerWith();
    SharedPreferences.setMockInitialValues({});
    quiet = 'normal';
    systemCalls.clear();
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    for (final ch in ['xyz.luan/audioplayers', 'xyz.luan/audioplayers.global', 'vibration', 'plugins.flutter.io/path_provider']) {
      messenger.setMockMethodCallHandler(MethodChannel(ch), (_) async => 1);
    }
    messenger.setMockMethodCallHandler(
      const MethodChannel('dexterous.com/flutter/local_notifications'),
      (call) async => call.method == 'getNotificationChannels' ? <Object>[] : true,
    );
    messenger.setMockMethodCallHandler(const MethodChannel('com.sahdev.ai/system'), (call) async {
      systemCalls.add(call.method);
      return call.method == 'quietMode' ? quiet : true;
    });
    await AudioService().reloadPreferences();
    await IncidentSounds.reload();
  });

  test('every kind starts on, with the chats sound, once: what phones had before', () {
    expect(IncidentSounds.kinds.map((k) => k.key), ['opened', 'warning', 'update', 'recovered', 'help', 'reminder']);
    for (final k in IncidentSounds.kinds) {
      expect(IncidentSounds.isOn(k.key), isTrue);
      expect(IncidentSounds.soundKey(k.key), AudioService().messageSoundKey);
      expect(IncidentSounds.beeps(k.key), 1);
      expect(RegExp(r'^sahdev_[a-z0-9_]{1,60}$').hasMatch(IncidentSounds.channelId(k.key)), isTrue, reason: 'the connector only takes ids of this shape');
    }
    expect(IncidentSounds.summary('opened'), 'Aurora · once');
  });

  test('choices reach WHMCS and the alerts the app shows itself', () async {
    await IncidentSounds.setOn('update', false);
    await IncidentSounds.setSound('opened', 'siren');
    await IncidentSounds.setBeeps('opened', 3);
    await IncidentSounds.setBeeps('warning', 7); // not a choice: once
    final payload = await NotificationPrefs.payload();
    expect(payload['incident_kinds'], {'opened': true, 'warning': true, 'update': false, 'recovered': true, 'help': true, 'reminder': true});
    final channels = payload['channels'] as Map;
    expect(channels['incident_opened'], 'sahdev_inc_opened_s_siren');
    expect(channels['incident_warning'], 'sahdev_inc_warning_s_aurora', reason: 'a kind without its own sound follows the chats sound');
    expect(channels['system'], 'sahdev_system_s_aurora');
    expect(IncidentSounds.beeps('warning'), 1);
    expect(IncidentSounds.summary('opened'), 'Siren · 3 beeps');
    expect(IncidentSounds.summary('update'), 'Off');

    expect(await NotificationPrefs.wants({'event_type': 'incident', 'kind': 'update'}), isFalse);
    expect(await NotificationPrefs.wants({'event_type': 'incident', 'kind': 'opened'}), isTrue);
    expect(await NotificationPrefs.wants({'event_type': 'incident', 'kind': 'something_new'}), isTrue, reason: 'an unknown kind is not dropped');
    await NotificationPrefs.setOn('incidents', false);
    expect(await NotificationPrefs.wants({'event_type': 'incident', 'kind': 'opened'}), isFalse, reason: 'Incidents off still stops every kind');

    await IncidentSounds.setSound('opened', null);
    expect(IncidentSounds.soundKey('opened'), 'aurora', reason: 'back to the chats sound');
  });

  test('a connector before 6.9.30 is told apart', () {
    expect(connectorBefore('6.9.27', '6.9.30'), isTrue);
    expect(connectorBefore('6.9.30', '6.9.30'), isFalse);
    expect(connectorBefore('7.0.0', '6.9.30'), isFalse);
    expect(connectorBefore(null, '6.9.30'), isFalse, reason: 'unknown is not judged');
  });

  test('the extra beeps: none for once, none on silent, and they stop when the alert is opened', () async {
    final audio = AudioService();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true);
    expect(systemCalls.where((m) => m == 'playDefaultSound'), isEmpty, reason: 'once: the notification itself beeped');

    quiet = 'silent';
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 5, stillShowing: () async => true);
    expect(systemCalls.where((m) => m == 'playDefaultSound'), isEmpty, reason: 'silent mode: no extra beeps');

    quiet = 'normal';
    var checks = 0;
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 0, stillShowing: () async => ++checks < 2);
    expect(systemCalls.where((m) => m == 'playDefaultSound').length, 1, reason: 'until opened: one beep, then the alert was gone');

    systemCalls.clear();
    final run = audio.repeatIncidentAlert(soundKey: 'system', beeps: 3, stillShowing: () async => true);
    await Future<void>.delayed(const Duration(milliseconds: 100));
    await audio.stopAlertRing(); // the app opened an alert
    await run;
    expect(systemCalls.where((m) => m == 'playDefaultSound'), isEmpty, reason: 'opening an alert stops the beeps');
  });

  test('Ring again if nobody answers: rounds for urgent kinds, stopped by opening the alert', () async {
    final audio = AudioService();
    AudioService.repeatGapForTest = const Duration(milliseconds: 50);
    addTearDown(() => AudioService.repeatGapForTest = null);
    expect((audio.repeatRounds, audio.repeatGapMinutes), (2, 2), reason: 'on by default: 2 rounds, 2 minutes apart');

    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true, ringAgain: true);
    expect(systemCalls.where((m) => m == 'playDefaultSound').length, 1, reason: 'round 2 beeps once more');

    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true);
    expect(systemCalls.where((m) => m == 'playDefaultSound'), isEmpty, reason: 'updates and the like do not ring again');

    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => false, ringAgain: true);
    expect(systemCalls.where((m) => m == 'playDefaultSound'), isEmpty, reason: 'opened or swiped away: no second round');

    await audio.setRepeatRounds(3);
    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true, ringAgain: true);
    expect(systemCalls.where((m) => m == 'playDefaultSound').length, 2, reason: '3 rounds: two more');

    await audio.setRepeatRounds(1);
    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true, ringAgain: true);
    expect(systemCalls.where((m) => m == 'playDefaultSound'), isEmpty, reason: 'Off');

    await audio.setRepeatGapMinutes(7);
    expect(audio.repeatGapMinutes, 2, reason: 'an unknown gap keeps the default');
    await audio.setRepeatGapMinutes(5);
    await audio.setRepeatRounds(2);
    await audio.reloadPreferences();
    expect((audio.repeatRounds, audio.repeatGapMinutes), (2, 5), reason: 'saved on the phone');
  });

  test('Do Not Disturb: incident alerts stay silent, a colleague asking for help rings through', () async {
    final audio = AudioService();
    AudioService.repeatGapForTest = const Duration(milliseconds: 50);
    addTearDown(() => AudioService.repeatGapForTest = null);
    await audio.setRepeatRounds(2);

    quiet = 'dnd';
    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true, ringAgain: true);
    expect(systemCalls.where((m) => m == 'playDefaultSound'), isEmpty, reason: 'a new incident in Do Not Disturb: silent');

    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true, ringAgain: true, throughQuiet: true);
    expect(systemCalls.where((m) => m == 'playDefaultSound').length, 2,
        reason: 'help asked in Do Not Disturb: the silenced first beep and round 2, on the alarm stream');

    quiet = 'normal';
    systemCalls.clear();
    await audio.repeatIncidentAlert(soundKey: 'system', beeps: 1, stillShowing: () async => true, ringAgain: true, throughQuiet: true);
    expect(systemCalls.where((m) => m == 'playDefaultSound').length, 1, reason: 'not quiet: the notification beeped, round 2 follows');
  });

  testWidgets('Settings: a kind\'s sheet turns it off, picks beeps and a sound', (tester) async {
    tester.view.physicalSize = const Size(1080, 3400);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MultiProvider(
      providers: [ChangeNotifierProvider<AuthProvider>(create: (_) => AuthProvider())],
      child: MaterialApp(theme: ThemeConfig.lightTheme, home: const NotificationSettingsScreen()),
    ));
    await tester.pumpAndSettle();

    expect(find.text('Incident alerts'), findsOneWidget);
    expect(find.text('New incident'), findsOneWidget);
    await tester.tap(find.byKey(const Key('incident-kind-opened')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('inc-beeps-opened-3')));
    await tester.pumpAndSettle();
    expect(find.text('Play 3 beeps'), findsOneWidget);
    await tester.scrollUntilVisible(find.byKey(const Key('inc-sound-opened-siren')), 300, scrollable: find.byType(Scrollable).last);
    await tester.tap(find.byKey(const Key('inc-sound-opened-siren')));
    await tester.pumpAndSettle();
    final prefs = await SharedPreferences.getInstance();
    expect(prefs.getInt('incident_opened_beeps'), 3);
    expect(prefs.getString('incident_opened_sound'), 'siren');
    Navigator.of(tester.element(find.byKey(const Key('inc-on-opened')))).pop();
    await tester.pumpAndSettle();
    expect(find.text('Siren · 3 beeps'), findsOneWidget, reason: 'the row shows the choice');

    await tester.tap(find.byKey(const Key('incident-kind-update')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('inc-on-update')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('inc-play-update')), findsNothing, reason: 'an alert that is off has no sound to choose');
    expect(prefs.getBool('incident_update_on'), isFalse);
    Navigator.of(tester.element(find.byKey(const Key('inc-on-update')))).pop();
    await tester.pumpAndSettle();
    expect(find.descendant(of: find.byKey(const Key('incident-kind-update')), matching: find.text('Off')), findsOneWidget);

    await tester.tap(find.byKey(const Key('notify-incidents')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('incident-kind-opened')), findsNothing, reason: 'incidents off: no choices per kind');
  });
}
