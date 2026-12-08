// Renders the incident screens with sample data to PNG files for a visual check.
// Skipped in normal runs; run it on purpose with:
//   SDV_CAPTURE=1 flutter test test/visual/incidents_capture_test.dart --update-goldens
// The PNGs land in test/visual/out/ (git-ignored).
import 'dart:io';

import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/incidents/alerts_screen.dart';
import 'package:sahdev_mobile/features/incidents/incident_detail_screen.dart';
import 'package:sahdev_mobile/features/incidents/incidents_screen.dart';
import 'package:sahdev_mobile/features/incidents/status_item_screen.dart';
import 'package:sahdev_mobile/features/incidents/status_store.dart';
import 'package:sahdev_mobile/features/tools/tools_api.dart';
import 'package:sahdev_mobile/features/tools/tools_screen.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'dart:convert';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/screens/notification_settings_screen.dart';
import 'package:sahdev_mobile/services/audio_service.dart';

import '../incidents_fixture.dart';
import '../monitor_fixture.dart';

final _run = Platform.environment.containsKey('SDV_CAPTURE');

Future<void> _loadFonts() async {
  Future<void> load(String family, List<String> files) async {
    final loader = FontLoader(family);
    for (final f in files) {
      loader.addFont(Future.value(ByteData.view(Uint8List.fromList(File(f).readAsBytesSync()).buffer)));
    }
    await loader.load();
  }

  const fonts = 'assets/fonts';
  final inter = ['$fonts/Inter-Regular.ttf', '$fonts/Inter-Medium.ttf', '$fonts/Inter-SemiBold.ttf', '$fonts/Inter-Bold.ttf'];
  await load('Inter', inter);
  await load('Roboto', inter);
  await load('GeistMono', ['$fonts/GeistMono-Regular.ttf', '$fonts/GeistMono-Medium.ttf', '$fonts/GeistMono-SemiBold.ttf']);
  final artifacts = File(Platform.resolvedExecutable).parent.parent.parent.path;
  await load('MaterialIcons', ['$artifacts/material_fonts/materialicons-regular.otf']);
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUpAll(() async {
    if (_run) await _loadFonts();
  });

  setUp(() {
    OpsClient.override = (action, params, post) async {
      final body = switch (action) {
        'mobile_incidents' => incidentsSummary(),
        'mobile_incident_detail' => incidentDetail(),
        'mobile_alerts' => alertsList(),
        'mobile_servers' => servers(),
        'mobile_server_action' => {'test': serverTest()},
        'mobile_status_page' => statusPage(),
        _ => null,
      };
      return body == null ? ApiResponse(success: false, message: 'No sample') : ApiResponse(success: true, data: {'status': 'success', ...body});
    };
  });

  Future<void> shot(WidgetTester tester, String name, Widget home, {bool dark = false, double height = 1688}) async {
    tester.view.physicalSize = Size(780, height);
    tester.view.devicePixelRatio = 2.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(
      debugShowCheckedModeBanner: false,
      theme: ThemeConfig.lightTheme,
      darkTheme: ThemeConfig.darkTheme,
      themeMode: dark ? ThemeMode.dark : ThemeMode.light,
      home: home,
    ));
    await tester.pumpAndSettle();
    await expectLater(find.byType(MaterialApp), matchesGoldenFile('out/$name.png'));
  }

  for (final dark in [false, true]) {
    final m = dark ? 'dark' : 'light';
    testWidgets('incidents $m', (t) => shot(t, '30-incidents-$m', const IncidentsScreen(), dark: dark), skip: !_run);
    testWidgets('incident $m', (t) => shot(t, '31-incident-$m', const IncidentDetailScreen(incidentId: 7), dark: dark, height: 3000), skip: !_run);
    testWidgets('alerts $m', (t) => shot(t, '32-alerts-$m', const AlertsScreen(), dark: dark), skip: !_run);
    testWidgets('servers $m', (t) => shot(t, '33-servers-$m', const IncidentsScreen(initialTab: 1), dark: dark), skip: !_run);
    testWidgets('status page $m', (t) => shot(t, '34-status-$m', const IncidentsScreen(initialTab: 2), dark: dark, height: 3000), skip: !_run);
    testWidgets('status item $m', (t) async {
      final store = StatusStore()..data = {'status': 'success', ...statusPage()};
      await shot(t, '35-status-item-$m', StatusItemScreen(store: store, itemId: 5, openIncident: (_) {}), dark: dark);
    }, skip: !_run);
    testWidgets('incident settings $m', (t) => shot(t, '36-settings-$m', const IncidentsScreen(initialTab: 3), dark: dark, height: 2600), skip: !_run);
    testWidgets('tools $m', (t) async {
      ToolsApi.client = () => MockClient((req) async => http.Response(jsonEncode(_toolAnswer(req)), 200));
      await shot(t, '37-tools-catalogue-$m', const ToolsScreen(), dark: dark, height: 2400);
      await t.enterText(find.byType(TextField), 'example.com');
      await t.pumpAndSettle();
      await t.tap(find.text('Check domain'));
      await t.pumpAndSettle();
      await t.tap(find.text('Mail security'));
      await t.pumpAndSettle();
      await expectLater(find.byType(MaterialApp), matchesGoldenFile('out/38-tools-checkup-$m.png'));
    }, skip: !_run);
    testWidgets('incident alert sounds $m', (t) async {
      AndroidFlutterLocalNotificationsPlugin.registerWith();
      final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
      for (final ch in ['xyz.luan/audioplayers', 'xyz.luan/audioplayers.global', 'vibration', 'plugins.flutter.io/path_provider']) {
        messenger.setMockMethodCallHandler(MethodChannel(ch), (_) async => 1);
      }
      messenger.setMockMethodCallHandler(const MethodChannel('dexterous.com/flutter/local_notifications'),
          (call) async => call.method == 'getNotificationChannels' ? <Object>[] : true);
      messenger.setMockMethodCallHandler(const MethodChannel('com.sahdev.ai/system'), (call) async => call.method == 'quietMode' ? 'normal' : true);
      SharedPreferences.setMockInitialValues({
        'incident_opened_sound': 'siren', 'incident_opened_beeps': 3, 'incident_warning_beeps': 0, 'incident_update_on': false,
        'notify_server_applies': true, 'notify_departments': '[]',
      });
      // The audio players' event streams have no test implementation; only this capture creates them first.
      final onError = FlutterError.onError;
      FlutterError.onError = (d) => d.exception is MissingPluginException ? null : onError?.call(d);
      await AudioService().reloadPreferences();
      t.view.physicalSize = const Size(780, 3000);
      t.view.devicePixelRatio = 2.0;
      addTearDown(t.view.reset);
      await t.pumpWidget(ChangeNotifierProvider<AuthProvider>(
        create: (_) => AuthProvider(),
        child: MaterialApp(
          debugShowCheckedModeBanner: false,
          theme: ThemeConfig.lightTheme,
          darkTheme: ThemeConfig.darkTheme,
          themeMode: dark ? ThemeMode.dark : ThemeMode.light,
          home: const NotificationSettingsScreen(),
        ),
      ));
      await t.pumpAndSettle();
      await expectLater(find.byType(MaterialApp), matchesGoldenFile('out/39-notify-incidents-$m.png'));
      await t.tap(find.byKey(const Key('incident-kind-opened')));
      await t.pumpAndSettle();
      await expectLater(find.byType(MaterialApp), matchesGoldenFile('out/40-incident-kind-sheet-$m.png'));
      FlutterError.onError = onError;
    }, skip: !_run);
  }
}

Map<String, dynamic> _toolAnswer(http.Request req) {
  Map<String, dynamic> t(String key, String group, String label, String about, String value, [List<Map<String, String>> options = const []]) =>
      {'key': key, 'group': group, 'label': label, 'about': about, 'value': value, 'sample': value == 'ip' ? '8.8.8.8' : 'example.com', 'options': options};
  if (req.method == 'GET') {
    return {
      'status': 'success',
      'open': true,
      'tools': [
        t('ssl', 'Website', 'SSL certificate', 'Is the padlock valid, and until when.', 'host'),
        t('redirect', 'Website', 'Redirects', 'Where a visitor ends up.', 'url'),
        t('secheaders', 'Website', 'Security headers', 'Protective headers a browser reads.', 'url'),
        t('emailsec', 'Email', 'Mail security', 'SPF and DMARC.', 'domain'),
        t('dns', 'Domain', 'DNS lookup', 'Records of one type.', 'domain', [{'name': 'type', 'default': 'A'}]),
        t('domainAge', 'Domain', 'Domain age', 'When it was registered.', 'domain'),
        t('dns-propagation', 'Domain', 'DNS propagation', 'Do resolvers agree.', 'domain'),
        t('ping', 'Network', 'Ping', 'Does it answer.', 'host'),
        t('geoip', 'Network', 'IP location', 'Where an address is registered.', 'ip'),
      ],
    };
  }
  final result = switch (req.url.pathSegments.last) {
    'ssl' => {'is_valid': true, 'days_remaining': 61, 'issuer': {'organizationName': "Let's Encrypt"}, 'valid_until': '2027-02-06'},
    'emailsec' => {'spf_found': true, 'spf_valid': true, 'dmarc_found': true, 'dmarc_valid': true, 'spf_record': 'v=spf1 include:_spf.example.net ~all', 'dmarc_record': 'v=DMARC1; p=none', 'dmarc_policy': 'none'},
    'dns' => {'records': ['93.184.215.14']},
    'domainAge' => {'created': '1995-08-14', 'age_days': 11438, 'registrar': 'IANA', 'days_until_expiry': 250},
    'dns-propagation' => {'fully_propagated': true, 'total_servers': 8, 'consistent_servers': 8, 'record_type': 'A', 'servers': []},
    'redirect' => {'final_url': 'https://example.com/', 'total_redirects': 1},
    'secheaders' => {'grade': 'C', 'missing': ['Content-Security-Policy', 'Permissions-Policy']},
    'ping' => {'packets_sent': 4, 'packets_received': 4, 'packet_loss_percent': 0, 'avg_ms': 12.4},
    _ => {},
  };
  return {'http_status': 200, 'ms': 240, 'error': '', 'result': result};
}
