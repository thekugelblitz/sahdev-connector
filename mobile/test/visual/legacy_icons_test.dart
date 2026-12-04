// Draws the launcher PNGs used by Android 7.1 and older (newer phones use the adaptive icon XML).
// Run only when the mark changes:
//   SDV_CAPTURE=1 flutter test test/visual/legacy_icons_test.dart
import 'dart:io';
import 'dart:ui' as ui;

import 'package:material_ui/material_ui.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';

final _run = Platform.environment.containsKey('SDV_CAPTURE');

void main() {
  const sizes = {'mdpi': 48, 'hdpi': 72, 'xhdpi': 96, 'xxhdpi': 144, 'xxxhdpi': 192};

  testWidgets('legacy launcher icons', (tester) async {
    for (final entry in sizes.entries) {
      final px = entry.value.toDouble();
      final key = GlobalKey();
      tester.view.physicalSize = Size(px, px);
      tester.view.devicePixelRatio = 1;
      await tester.pumpWidget(MaterialApp(
        theme: ThemeConfig.darkTheme,
        debugShowCheckedModeBanner: false,
        home: Center(
          child: RepaintBoundary(
            key: key,
            child: SizedBox.square(
              dimension: px,
              child: DecoratedBox(
                // Ink square with the same corner ratio as the brand's small icon (13 of 64).
                decoration: BoxDecoration(color: const Color(0xFF141210), borderRadius: BorderRadius.circular(px * 13 / 64)),
                child: Center(child: SdMark(size: px * 0.78, color: const Color(0xFFFBF7F1))),
              ),
            ),
          ),
        ),
      ));
      await tester.pump();
      final boundary = key.currentContext!.findRenderObject()! as RenderRepaintBoundary;
      await tester.runAsync(() async {
        final image = await boundary.toImage();
        final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
        File('android/app/src/main/res/mipmap-${entry.key}/ic_launcher.png').writeAsBytesSync(bytes!.buffer.asUint8List());
      });
    }
    tester.view.reset();
  }, skip: !_run);
}
