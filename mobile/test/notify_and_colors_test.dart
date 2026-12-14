import 'dart:convert';

import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sahdev_mobile/config/accents.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/providers/theme_provider.dart';
import 'package:sahdev_mobile/screens/color_settings_screen.dart';
import 'package:sahdev_mobile/screens/get_started_screen.dart';
import 'package:sahdev_mobile/screens/notification_settings_screen.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/services/audio_service.dart';
import 'package:sahdev_mobile/services/notification_prefs.dart';
import 'package:sahdev_mobile/services/notification_service.dart';

const _white = Color(0xFFFFFFFF);

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  String? quiet = 'normal';

  setUp(() {
    // flutter_local_notifications 23 registers its Android side through the plugin registrant,
    // which tests do not run.
    AndroidFlutterLocalNotificationsPlugin.registerWith();
    SharedPreferences.setMockInitialValues({});
    quiet = 'normal';
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    for (final ch in ['xyz.luan/audioplayers', 'xyz.luan/audioplayers.global', 'vibration', 'plugins.flutter.io/path_provider']) {
      messenger.setMockMethodCallHandler(MethodChannel(ch), (_) async => 1);
    }
    messenger.setMockMethodCallHandler(
      const MethodChannel('dexterous.com/flutter/local_notifications'),
      (call) async => call.method == 'getNotificationChannels' ? <Object>[] : true,
    );
    messenger.setMockMethodCallHandler(
      const MethodChannel('com.sahdev.ai/system'),
      (call) async => call.method == 'quietMode' ? quiet : true,
    );
  });

  group('accent colours', () {
    final picks = <Color>[
      // The Sahdev orange keeps the house tokens (white on its button is 3.8:1, large-text level).
      for (final a in [...SdAccent.singles, ...SdAccent.multis]) ...a.colors.where((c) => c != SdAccent.kilnColor),
      const Color(0xFFFFFF00), // pale yellow
      _white,
      const Color(0xFF000000),
      const Color(0xFF7F7F7F),
      const Color(0xFF00FFFF),
    ];

    test('every colour stays readable in light, dark and AMOLED', () {
      for (final (name, set) in [('light', SdColors.light), ('dark', SdColors.dark), ('amoled', SdColors.black)]) {
        final ground = name == 'light' ? set.paper : set.surface;
        for (final color in picks) {
          final t = set.accented(color);
          final hex = SdAccent.hex(color);
          expect(SdAccent.contrast(t.btn, _white), greaterThanOrEqualTo(4.5), reason: '$name $hex: white on buttons');
          expect(SdAccent.contrast(t.rust, ground), greaterThanOrEqualTo(4.5), reason: '$name $hex: accent text');
          expect(SdAccent.contrast(t.brand, ground), greaterThanOrEqualTo(3), reason: '$name $hex: focus rings and progress');
        }
      }
    });

    test('the Sahdev orange keeps the exact tokens', () {
      expect(identical(SdColors.light.accented(SdAccent.kilnColor), SdColors.light), isTrue);
      expect(identical(SdColors.dark.accented(SdAccent.kilnColor), SdColors.dark), isTrue);
    });

    test('hex codes read with or without # and in short form', () {
      expect(SdAccent.parseHex('#1e7be6'), const Color(0xFF1E7BE6));
      expect(SdAccent.parseHex('F80'), const Color(0xFFFF8800));
      expect(SdAccent.parseHex('zzz'), isNull);
      expect(SdAccent.parseHex('12345'), isNull);
      expect(SdAccent.hex(const Color(0xFF0A0B0C)), '0A0B0C');
    });

    test('the chosen accent, custom colour and mix come back after a restart', () async {
      final a = ThemeProvider();
      await a.init();
      expect(a.accent, SdAccent.kiln);
      await a.setAccent(SdAccent.custom(const Color(0xFF123456)));
      var b = ThemeProvider();
      await b.init();
      expect(b.accent.key, 'custom');
      expect(b.accent.primary, const Color(0xFF123456));

      await b.setAccent(SdAccent.mix(const [Color(0xFF112233), Color(0xFF445566), Color(0xFF778899)]));
      b = ThemeProvider();
      await b.init();
      expect(b.accent.key, 'mix');
      expect(b.accent.colors, hasLength(3));
      expect(b.customColor, const Color(0xFF123456), reason: 'the custom colour is kept apart from the mix');
    });

    test('a multi-colour accent gives each tab its own theme', () async {
      final p = ThemeProvider();
      await p.setAccent(SdAccent.multis.first);
      final chats = p.tabColors(0, dark: false), tickets = p.tabColors(1, dark: false);
      expect(chats.btn, isNot(tickets.btn));
      expect(p.lightTheme.extension<SdColors>()!.btn, chats.btn, reason: 'screens outside the tabs use the first colour');
      await p.setAccent(SdAccent.singles[1]);
      expect(p.tabColors(3, dark: true).btn, p.darkTheme.extension<SdColors>()!.btn);
    });
  });

  group('notification choices', () {
    test('pushes map to the kinds in Settings', () {
      expect(NotificationPrefs.kindOf({'event_type': 'summon'}), 'summons');
      expect(NotificationPrefs.kindOf({'event_type': 'ticket', 'action_type': 'reply'}), 'ticket_replies');
      expect(NotificationPrefs.kindOf({'event_type': 'ticket', 'action_type': 'new'}), 'new_tickets');
      expect(NotificationPrefs.kindOf({'event_type': 'chat_message'}), 'chat_messages');
      expect(NotificationPrefs.kindOf({'event_type': 'something_new'}), '');
    });

    test('the old switches carry over, and a department turned off silences its tickets', () async {
      SharedPreferences.setMockInitialValues({'pref_notify_tickets': false});
      expect(await NotificationPrefs.isOn('new_tickets'), isFalse);
      expect(await NotificationPrefs.isOn('ticket_replies'), isFalse);
      expect(await NotificationPrefs.isOn('summons'), isTrue);

      await NotificationPrefs.setOn('ticket_replies', true);
      await NotificationPrefs.setDepartment(4, false);
      expect(await NotificationPrefs.wants({'event_type': 'ticket', 'action_type': 'reply', 'department_id': '4'}), isFalse);
      expect(await NotificationPrefs.wants({'event_type': 'ticket', 'action_type': 'reply', 'department_id': '2'}), isTrue);
      expect(await NotificationPrefs.wants({'event_type': 'ticket', 'action_type': 'new', 'department_id': '2'}), isFalse);
      expect(await NotificationPrefs.wants({'event_type': 'unknown'}), isTrue, reason: 'unknown kinds are not dropped');

      final payload = await NotificationPrefs.payload();
      expect(payload['departments_off'], [4]);
      expect((payload['channels'] as Map).keys, containsAll(['summon', 'chat', 'ticket', 'system']));
    });

    test('channel ids carry the category and the sound', () {
      expect(NotificationService.channelId('chat', 'aurora'), 'sahdev_chat_s_aurora');
      expect(RegExp(r'^sahdev_[a-z0-9_]{1,60}$').hasMatch(NotificationService.channelId('summon', 'system')), isTrue,
          reason: 'the connector only accepts ids of this shape');
    });

    test('the app adds nothing under Do Not Disturb or silent, and only vibration on vibrate', () {
      expect(AudioService.allowedIn('dnd'), (sound: false, vibrate: false));
      expect(AudioService.allowedIn('silent'), (sound: false, vibrate: false));
      expect(AudioService.allowedIn('vibrate'), (sound: false, vibrate: true));
      expect(AudioService.allowedIn('normal'), (sound: true, vibrate: true));
      expect(AudioService.allowedIn(null), (sound: true, vibrate: false), reason: 'no vibration when the mode is unknown');
    });

    test('sync tells a stored answer, an older connector and no connection apart', () async {
      Future<bool?> run(http.Response Function(http.Request) reply) => NotificationPrefs.sync(
            baseUrl: 'https://billing.example.com',
            token: 'tok',
            fcmToken: 'fcm',
            api: ApiService(client: MockClient((r) async => reply(r))),
          );

      final sent = <http.Request>[];
      expect(
        await run((r) {
          sent.add(r);
          return http.Response(jsonEncode({
            'status': 'success',
            'departments': [
              {'id': 1, 'name': 'Sales'}
            ],
            'saved': 1,
          }), 200);
        }),
        isTrue,
      );
      expect(sent.single.bodyFields['action'] ?? sent.single.url.queryParameters['action'], 'mobile_notify_prefs');
      expect(jsonDecode(sent.single.bodyFields['prefs']!)['summons'], isTrue);
      expect(await NotificationPrefs.serverApplies(), isTrue);
      expect((await NotificationPrefs.departments()).single['name'], 'Sales');

      expect(await run((_) => throw http.ClientException('offline')), isNull);
      expect(await NotificationPrefs.serverApplies(), isTrue, reason: 'no connection keeps the last answer');

      expect(await run((_) => http.Response('{"status":"error","message":"Unsupported action"}', 400)), isFalse);
      expect(await NotificationPrefs.serverApplies(), isFalse);
    });
  });

  Widget app(Widget home, {ThemeProvider? theme}) => MultiProvider(
        providers: [
          ChangeNotifierProvider<AuthProvider>(create: (_) => AuthProvider()),
          ChangeNotifierProvider<ThemeProvider>(create: (_) => theme ?? ThemeProvider()),
        ],
        child: Consumer<ThemeProvider>(
          builder: (_, t, __) => MaterialApp(theme: t.lightTheme, home: home),
        ),
      );

  void tallView(WidgetTester tester) {
    tester.view.physicalSize = const Size(1080, 3200);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
  }

  testWidgets('Notifications: kinds, departments, the quiet card and ring length', (tester) async {
    tallView(tester);
    quiet = 'dnd';
    SharedPreferences.setMockInitialValues({
      'notify_departments': jsonEncode([
        {'id': 1, 'name': 'Sales'},
        {'id': 2, 'name': 'Billing'},
      ]),
      'notify_server_applies': true,
      'pref_alert_mode': 'chime',
    });
    await AudioService().reloadPreferences();
    await tester.pumpWidget(app(const NotificationSettingsScreen()));
    await tester.pumpAndSettle();

    expect(find.text('Do Not Disturb is on'), findsOneWidget);

    // Tickets: departments live in the tickets sheet; the row counts them.
    expect(find.text('New tickets and replies · 2 of 2 departments'), findsOneWidget);
    await tester.tap(find.byKey(const Key('alert-tickets')));
    await tester.pumpAndSettle();
    expect(find.text('Sales'), findsOneWidget);
    expect(find.text('Billing'), findsOneWidget);
    await tester.tap(find.byKey(const Key('notify-dept-2')));
    await tester.pumpAndSettle();
    Navigator.of(tester.element(find.byKey(const Key('notify-dept-2')))).pop();
    await tester.pumpAndSettle();
    expect(find.text('New tickets and replies · 1 of 2 departments'), findsOneWidget);

    // Live chat: visitors switch in the chat sheet.
    await tester.tap(find.byKey(const Key('alert-chats')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('notify-visitors')));
    await tester.pumpAndSettle();
    Navigator.of(tester.element(find.byKey(const Key('notify-visitors')))).pop();
    await tester.pumpAndSettle();
    final prefs = await SharedPreferences.getInstance();
    expect(prefs.getStringList('notify_departments_off'), ['2']);
    expect(prefs.getBool('notify_visitors'), isFalse);
    expect(find.textContaining('Messages · '), findsOneWidget, reason: 'the chat row drops visitors');

    // Someone asks for a person: how it plays and ring length.
    await tester.tap(find.byKey(const Key('alert-summons')));
    await tester.pumpAndSettle();
    expect(find.text('5 s'), findsNothing);
    await tester.tap(find.text('Ring like a call'));
    await tester.pumpAndSettle();
    expect(find.text('5 s'), findsOneWidget);
    expect(find.text('Until I open it'), findsOneWidget);
    await tester.tap(find.text('Sound once'));
    await tester.pumpAndSettle();
    expect(find.text('5 s'), findsNothing);
  });

  testWidgets('Colors: a preset, a set, a custom colour, a mix and back to orange', (tester) async {
    tallView(tester);
    final theme = ThemeProvider();
    await tester.pumpWidget(app(const ColorSettingsScreen(), theme: theme));
    await tester.pumpAndSettle();

    Color primaryAt(String text) => Theme.of(tester.element(find.text(text).first)).colorScheme.primary;
    expect(primaryAt('Reply'), SdColors.light.btn);

    await tester.tap(find.byKey(const Key('accent-ocean')));
    await tester.pumpAndSettle();
    expect(theme.accent.key, 'ocean');
    expect(primaryAt('Reply'), SdColors.light.accented(const Color(0xFF1E7BE6)).btn);
    expect((await SharedPreferences.getInstance()).getString('app_accent'), 'ocean');

    await tester.tap(find.byKey(const Key('accent-spectrum')));
    await tester.pumpAndSettle();
    expect(theme.accent.isMulti, isTrue);

    await tester.tap(find.byKey(const Key('accent-custom')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('custom-hex')), 'FFD400');
    await tester.pumpAndSettle();
    expect(find.text('Buttons use a deeper shade of this color so white text stays readable.'), findsOneWidget);
    await tester.tap(find.byKey(const Key('custom-use')));
    await tester.pumpAndSettle();
    expect(theme.accent.key, 'custom');
    expect(theme.accent.primary, const Color(0xFFFFD400));
    expect(SdAccent.contrast(Theme.of(tester.element(find.text('Reply').first)).colorScheme.primary, _white), greaterThanOrEqualTo(4.5));

    await tester.tap(find.byKey(const Key('accent-mix-edit')));
    await tester.pumpAndSettle();
    expect(find.text('Your mix'), findsWidgets);
    await tester.tap(find.byKey(const Key('mix-use')));
    await tester.pumpAndSettle();
    expect(theme.accent.key, 'mix');
    expect(theme.accent.colors, hasLength(5));

    await tester.tap(find.byKey(const Key('accent-reset')));
    await tester.pumpAndSettle();
    expect(theme.accent, SdAccent.kiln);
    expect(find.byKey(const Key('accent-reset')), findsNothing);
  });

  testWidgets('Get started: three pages, a live colour, then pairing; shown once', (tester) async {
    tallView(tester);
    final theme = ThemeProvider();
    expect(await GetStartedScreen.due(), isTrue);
    await tester.pumpWidget(app(const GetStartedScreen(), theme: theme));
    await tester.pumpAndSettle();

    expect(find.textContaining('Your support desk', findRichText: true), findsOneWidget);
    await tester.tap(find.byKey(const Key('get-started-next')));
    await tester.pumpAndSettle();
    expect(find.textContaining('Alerts that respect your phone', findRichText: true), findsOneWidget);
    await tester.tap(find.byKey(const Key('get-started-next')));
    await tester.pumpAndSettle();
    expect(find.textContaining('Make it yours', findRichText: true), findsOneWidget);
    expect(find.text('Pair this phone'), findsOneWidget);

    await tester.tap(find.byKey(const Key('accent-emerald')));
    await tester.pumpAndSettle();
    expect(theme.accent.key, 'emerald');

    await tester.tap(find.byKey(const Key('get-started-next')));
    await tester.pumpAndSettle();
    expect(find.text('Scan pairing code'), findsWidgets);
    expect(await GetStartedScreen.due(), isFalse);
  });

  testWidgets('Get started: Skip goes straight to pairing', (tester) async {
    tallView(tester);
    await tester.pumpWidget(app(const GetStartedScreen()));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('get-started-skip')));
    await tester.pumpAndSettle();
    expect(find.text('Scan pairing code'), findsWidgets);
    expect(await GetStartedScreen.due(), isFalse);
  });
}
