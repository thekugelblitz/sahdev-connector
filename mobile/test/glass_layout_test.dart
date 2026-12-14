import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:sahdev_mobile/providers/theme_provider.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';

// The home shell's layout in small: a frosted bar in a Scaffold with extendBody, and a tab read below
// that Scaffold. The tab's list must get room for the bar at the bottom and the glass top above it.
void main() {
  testWidgets('a tab list gets room for the frosted bar and the glass top', (t) async {
    final theme = ThemeProvider();
    late EdgeInsets seen;
    await t.binding.setSurfaceSize(const Size(400, 800));
    await t.pumpWidget(ChangeNotifierProvider.value(
      value: theme,
      child: MaterialApp(
        theme: theme.lightTheme,
        home: Scaffold(
          extendBody: true,
          bottomNavigationBar: const SizedBox(height: 80),
          body: Builder(
            builder: (context) => MediaQuery.removePadding(
              context: context,
              removeTop: false,
              child: SdTabPage(
                appBar: AppBar(title: const Text('Tickets')),
                header: const [SizedBox(key: Key('search'), height: 50)],
                body: (context) {
                  seen = MediaQuery.paddingOf(context);
                  return const SizedBox.expand();
                },
              ),
            ),
          ),
        ),
      ),
    ));
    await t.pumpAndSettle();

    expect(seen.bottom, 80);
    expect(seen.top, t.getBottomLeft(find.byKey(const Key('search'))).dy);
  });
}
