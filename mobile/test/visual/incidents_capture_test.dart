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
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';

import '../incidents_fixture.dart';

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
  }
}
