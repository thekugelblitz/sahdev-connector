import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:sahdev_mobile/providers/theme_provider.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';

// The home shell's layout in small: a frosted bar in a Scaffold with extendBody, and a tab whose
// MediaQuery is read below that Scaffold. The tab's button must sit above the bar, not behind it.
void main() {
  testWidgets('a tab button sits above the frosted bottom bar', (t) async {
    final theme = ThemeProvider();
    await t.binding.setSurfaceSize(const Size(400, 800));
    await t.pumpWidget(ChangeNotifierProvider.value(
      value: theme,
      child: MaterialApp(
        theme: theme.lightTheme,
        home: Scaffold(
          extendBody: true,
          bottomNavigationBar: const SizedBox(key: Key('bar'), height: 80),
          body: Builder(
            builder: (context) => MediaQuery.removePadding(
              context: context,
              removeTop: false,
              child: SdTabPage(
                appBar: AppBar(title: const Text('Tickets')),
                floatingActionButton: FloatingActionButton.extended(
                  key: const Key('fab'),
                  onPressed: () {},
                  label: const Text('New ticket'),
                ),
                body: (_) => const SizedBox.expand(),
              ),
            ),
          ),
        ),
      ),
    ));
    await t.pump();

    final barTop = t.getTopLeft(find.byKey(const Key('bar'))).dy;
    expect(t.getBottomLeft(find.byKey(const Key('fab'))).dy, lessThanOrEqualTo(barTop));
    expect(t.getSize(find.byKey(const Key('fab'))).height, lessThanOrEqualTo(48)); // 44 drawn, 48 tap area
  });
}
