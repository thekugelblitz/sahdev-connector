// Lays the PNGs from screens_capture_test.dart side by side into one image for review.
//   SDV_CAPTURE=1 flutter test test/visual/contact_sheet_test.dart --update-goldens
import 'dart:io';
import 'dart:ui' as ui;

import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';

final _run = Platform.environment.containsKey('SDV_CAPTURE');

void main() {
  for (final theme in ['light', 'dark']) {
    testWidgets('contact sheet $theme', (tester) async {
      final files = Directory('test/visual/out').listSync().whereType<File>().where((f) => f.path.endsWith('-$theme.png') && !f.uri.pathSegments.last.startsWith('sheet-')).toList()
        ..sort((a, b) => a.path.compareTo(b.path));
      final images = <ui.Image>[];
      await tester.runAsync(() async {
        for (final f in files) {
          final codec = await ui.instantiateImageCodec(f.readAsBytesSync(), targetWidth: 390);
          images.add((await codec.getNextFrame()).image);
        }
      });
      const cols = 5;
      final rows = (images.length / cols).ceil();
      tester.view.physicalSize = Size(cols * 410.0 + 20, rows * 864.0 + 20);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(Directionality(
        textDirection: TextDirection.ltr,
        child: ColoredBox(
          color: theme == 'light' ? const Color(0xFFEDE6DA) : const Color(0xFF050505),
          child: Padding(
            padding: const EdgeInsets.all(10),
            child: Wrap(children: [
              for (final img in images)
                Padding(
                  padding: const EdgeInsets.all(10),
                  child: ClipRRect(borderRadius: BorderRadius.circular(24), child: RawImage(image: img, width: 390, height: 844, fit: BoxFit.cover)),
                ),
            ]),
          ),
        ),
      ));
      await expectLater(find.byType(ColoredBox).first, matchesGoldenFile('out/sheet-$theme.png'));
    }, skip: !_run);
  }
}
