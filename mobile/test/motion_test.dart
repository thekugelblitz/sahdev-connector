import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';

Widget app(Widget home, {bool still = false}) => MaterialApp(
      theme: ThemeConfig.lightTheme,
      builder: (context, child) => MediaQuery(data: MediaQuery.of(context).copyWith(disableAnimations: still), child: child!),
      home: Scaffold(body: home),
    );

double opacityOver(WidgetTester t, String text) {
  final o = find.ancestor(of: find.text(text), matching: find.descendant(of: find.byType(SdEnter), matching: find.byType(Opacity)));
  return o.evaluate().isEmpty ? 1 : t.widget<Opacity>(o.first).opacity;
}

void main() {
  testWidgets('a menu is open within 180 ms, ticks, and answers a choice', (t) async {
    final ticks = <Object?>[];
    t.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, (c) async {
      if (c.method == 'HapticFeedback.vibrate') ticks.add(c.arguments);
      return null;
    });
    addTearDown(() => t.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, null));
    String? picked;
    await t.pumpWidget(app(SdMenuButton<String>(
      onSelected: (v) => picked = v,
      itemBuilder: (_) => const [PopupMenuItem(value: 'a', child: Text('Copy'))],
    )));
    await t.tap(find.byType(SdMenuButton<String>));
    await t.pump();
    await t.pump(const Duration(milliseconds: 180));
    expect(ModalRoute.of(t.element(find.text('Copy')))!.animation!.isCompleted, isTrue);
    expect(ticks, isNotEmpty);
    await t.tap(find.text('Copy'));
    await t.pumpAndSettle();
    expect(picked, 'a');
  });

  testWidgets('a page change takes 300 ms on Android, and its content does not fade in a second time', (t) async {
    await t.pumpWidget(app(const SizedBox()));
    Navigator.of(t.element(find.byType(Scaffold))).push(MaterialPageRoute<void>(builder: (_) => const Scaffold(body: SdEnter(child: Text('Inside')))));
    await t.pump();
    await t.pump(const Duration(milliseconds: 50));
    expect(opacityOver(t, 'Inside'), 1);
    await t.pump(const Duration(milliseconds: 260));
    expect(ModalRoute.of(t.element(find.text('Inside')))!.animation!.isCompleted, isTrue);
  });

  testWidgets('what arrives later rises in; rows reached by scrolling show at once', (t) async {
    await t.pumpWidget(app(const SizedBox()));
    await t.pumpAndSettle();
    await t.pumpWidget(app(ListView.builder(itemCount: 60, itemBuilder: (_, i) => SdEnter(child: SizedBox(height: 100, child: Text('row $i'))))));
    await t.pump(const Duration(milliseconds: 40));
    expect(opacityOver(t, 'row 0'), inExclusiveRange(0, 1));
    await t.pumpAndSettle();

    final finger = await t.startGesture(t.getCenter(find.byType(ListView)));
    for (var i = 0; i < 12; i++) {
      await finger.moveBy(const Offset(0, -100));
      await t.pump(const Duration(milliseconds: 8));
    }
    expect(opacityOver(t, 'row 13'), 1);
    await finger.up();
    await t.pumpAndSettle();
  });

  testWidgets('SdReveal opens smoothly, and at once with less motion', (t) async {
    Future<double> heightAfter20ms(bool still) async {
      await t.pumpWidget(app(const Column(children: [SdReveal(child: null)]), still: still));
      await t.pumpWidget(app(const Column(children: [SdReveal(child: SizedBox(height: 100, width: 50))]), still: still));
      await t.pump();
      await t.pump(const Duration(milliseconds: 20));
      final h = t.getSize(find.byType(SdReveal)).height;
      await t.pumpAndSettle();
      expect(t.getSize(find.byType(SdReveal)).height, 100);
      return h;
    }

    expect(await heightAfter20ms(false), inExclusiveRange(0, 100));
    await t.pumpWidget(const SizedBox());
    expect(await heightAfter20ms(true), 100);
  });
}
