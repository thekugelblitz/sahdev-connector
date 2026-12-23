// Draws the Business screens with invented data on the light, dark and black themes, for a visual check.
// Skipped in normal runs; run it on purpose with:
//   SDV_CAPTURE=1 SDV_OUT=<folder outside the repo> flutter test test/visual/business_capture_test.dart
// The PNGs go to SDV_OUT, never into the tracked tree.
import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/business/business_screen.dart';
import 'package:sahdev_mobile/features/business/draft_sheet.dart';
import 'package:sahdev_mobile/features/business/finding_detail_screen.dart';
import 'package:sahdev_mobile/features/business/report_view.dart';
import 'package:sahdev_mobile/features/business/business_api.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';

import '../business_fixture.dart';

final _run = Platform.environment.containsKey('SDV_CAPTURE');
final _out = Platform.environment['SDV_OUT'] ?? '';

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
      final body = action == 'mobile_bi'
          ? switch (params['op']) {
              'catalog' => catalog(),
              'findings' => findingsAnswer(),
              _ => params['key'] == 'locked' ? lockedAnswer() : reportAnswer(),
            }
          : {
              'status': 'success',
              'draft': {
                'subject': 'A change to your hosting price',
                'body': 'Hello {\$client_name},\n\nFrom 1 February 2027 your hosting plan will cost 10% more. Nothing changes until then.\n\nKind regards',
                'model': 'Example model',
                'note': 'Check these figures before you send: 10.',
                'hint': '{\$client_name} is filled in by WHMCS when the text is sent as a mass mail.',
              },
            };
      return ApiResponse(success: true, data: body);
    };
  });

  final themes = {'light': ThemeConfig.lightTheme, 'dark': ThemeConfig.darkTheme, 'black': ThemeConfig.amoledTheme};
  final key = GlobalKey();

  Future<void> shot(WidgetTester tester, String name, Widget home, ThemeData theme, {double height = 1688}) async {
    tester.view.physicalSize = Size(780, height);
    tester.view.devicePixelRatio = 2.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(RepaintBoundary(
      key: key,
      child: MaterialApp(debugShowCheckedModeBanner: false, theme: theme, home: home),
    ));
    await tester.pumpAndSettle();
    await _save(tester, name);
  }

  for (final e in themes.entries) {
    final t = e.key, theme = e.value;
    testWidgets('overview $t', (tester) async {
      await shot(tester, 'business-overview-$t', const BusinessScreen(initialTab: 'overview'), theme, height: 1800);
      await tester.drag(find.byType(ListView).last, const Offset(0, -1500));
      await tester.pumpAndSettle();
      await _save(tester, 'business-overview-$t-b');
      await tester.drag(find.byType(ListView).last, const Offset(0, -1500));
      await tester.pumpAndSettle();
      await _save(tester, 'business-overview-$t-c');
    }, skip: !_run);
    testWidgets('ask $t', (tester) => shot(tester, 'business-ask-$t', Scaffold(appBar: AppBar(title: const Text('Ask')), body: SingleChildScrollView(padding: const EdgeInsets.all(16), child: ReportBody(report: askReport()))), theme, height: 1300), skip: !_run);
    testWidgets('inbox $t', (tester) => shot(tester, 'business-inbox-$t', const BusinessScreen(initialTab: 'inbox'), theme, height: 1900), skip: !_run);
    testWidgets('finding $t', (tester) => shot(tester, 'business-finding-$t', FindingDetailScreen(item: finding(), adminUrl: adminUrl), theme, height: 2000), skip: !_run);
    testWidgets('locked $t', (tester) => shot(tester, 'business-locked-$t', const Scaffold(body: ReportView(reportKey: 'locked', view: BizView())), theme, height: 1000), skip: !_run);
    testWidgets('draft $t', (tester) async {
      await shot(
        tester,
        'business-draft-$t',
        Builder(
          builder: (ctx) => Scaffold(
            body: Center(
              child: FilledButton(
                onPressed: () => showBizDraftSheet(ctx, title: 'Draft the price notice', ask: () => OpsClient.override!('mobile_bi_write', {}, true)),
                child: const Text('open'),
              ),
            ),
          ),
        ),
        theme,
      );
      await tester.tap(find.text('open'));
      await tester.pumpAndSettle();
      await _save(tester, 'business-draft-$t');
    }, skip: !_run);
  }
}

Future<void> _save(WidgetTester tester, String name) async {
  final boundary = tester.renderObject<RenderRepaintBoundary>(find.byType(RepaintBoundary).first);
  await tester.runAsync(() async {
    final image = await boundary.toImage(pixelRatio: 1.5);
    final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
    final dir = Directory(_out)..createSync(recursive: true);
    File('${dir.path}/$name.png').writeAsBytesSync(bytes!.buffer.asUint8List());
  });
}
