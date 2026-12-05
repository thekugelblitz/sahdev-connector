import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../config/accents.dart';
import '../providers/theme_provider.dart';
import '../ui/sd_ui.dart';
import 'color_settings_screen.dart';
import 'login_screen.dart';

/// Get started: three short pages before the first pairing (what the app does, how alerts behave,
/// and a colour), shown once. Skip goes straight to pairing.
class GetStartedScreen extends StatefulWidget {
  static const doneKey = 'sdv_get_started_done';

  const GetStartedScreen({super.key});

  /// Whether to show it: not yet seen on this phone.
  static Future<bool> due() async => !((await SharedPreferences.getInstance()).getBool(doneKey) ?? false);

  @override
  State<GetStartedScreen> createState() => _GetStartedScreenState();
}

class _GetStartedScreenState extends State<GetStartedScreen> {
  final _pages = PageController();
  int _page = 0;
  static const _count = 3;

  @override
  void dispose() {
    _pages.dispose();
    super.dispose();
  }

  Future<void> _finish() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool(GetStartedScreen.doneKey, true);
    if (!mounted) return;
    Navigator.of(context).pushReplacement(PageRouteBuilder(
      transitionDuration: const Duration(milliseconds: 260),
      pageBuilder: (_, __, ___) => const LoginScreen(),
      transitionsBuilder: (_, a, __, child) => FadeTransition(opacity: CurvedAnimation(parent: a, curve: Curves.easeOutCubic), child: child),
    ));
  }

  void _next() {
    HapticFeedback.selectionClick();
    if (_page == _count - 1) {
      _finish();
      return;
    }
    _pages.nextPage(
      duration: context.reduceMotion ? const Duration(milliseconds: 1) : const Duration(milliseconds: 380),
      curve: Curves.easeOutCubic,
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final last = _page == _count - 1;
    return Scaffold(
      body: SafeArea(
        child: Column(children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 8, 8, 0),
            child: Row(children: [
              const SdMark(size: 26),
              const SizedBox(width: 8),
              Text('Sahdev', style: context.tt.titleSmall),
              const Spacer(),
              AnimatedOpacity(
                opacity: last ? 0 : 1,
                duration: const Duration(milliseconds: 160),
                child: TextButton(key: const Key('get-started-skip'), onPressed: last ? null : _finish, child: const Text('Skip')),
              ),
            ]),
          ),
          Expanded(
            child: PageView(
              controller: _pages,
              onPageChanged: (i) => setState(() => _page = i),
              children: const [_DeskPage(), _AlertsPage(), _ColorPage()],
            ),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(24, 8, 24, 16),
            child: Row(children: [
              Semantics(
                label: 'Page ${_page + 1} of $_count',
                child: ExcludeSemantics(
                  child: Row(children: [
                    for (var i = 0; i < _count; i++)
                      AnimatedContainer(
                        duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 240),
                        curve: Curves.easeOutCubic,
                        margin: const EdgeInsets.only(right: 6),
                        width: i == _page ? 22 : 7,
                        height: 7,
                        decoration: BoxDecoration(color: i == _page ? c.btn : c.line2, borderRadius: BorderRadius.circular(4)),
                      ),
                  ]),
                ),
              ),
              const Spacer(),
              FilledButton(
                key: const Key('get-started-next'),
                onPressed: _next,
                style: FilledButton.styleFrom(minimumSize: const Size(140, 52)),
                child: Text(last ? 'Pair this phone' : 'Next'),
              ),
            ]),
          ),
        ]),
      ),
    );
  }
}

/// One page: the picture, then the headline (with a quieter second sentence) and a short body.
class _Page extends StatelessWidget {
  final Widget visual;
  final String lead, rest, body;
  const _Page({required this.visual, required this.lead, required this.rest, required this.body});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return LayoutBuilder(
      builder: (context, box) => SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(24, 16, 24, 16),
        child: ConstrainedBox(
          constraints: BoxConstraints(minHeight: box.maxHeight - 32),
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 440),
              child: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                visual,
                const SizedBox(height: 32),
                Text.rich(
                  TextSpan(children: [
                    TextSpan(text: '$lead '),
                    TextSpan(text: rest, style: TextStyle(color: c.soft)),
                  ]),
                  style: context.tt.headlineMedium,
                ),
                const SizedBox(height: 12),
                Text(body, style: context.tt.bodyLarge!.copyWith(color: c.mute)),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}

/// Page 1: what comes to the phone, as the rows it shows.
class _DeskPage extends StatefulWidget {
  const _DeskPage();

  @override
  State<_DeskPage> createState() => _DeskPageState();
}

class _DeskPageState extends State<_DeskPage> with SingleTickerProviderStateMixin {
  late final _rise = AnimationController(vsync: this, duration: const Duration(milliseconds: 900));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (context.reduceMotion) {
      _rise.value = 1;
    } else if (!_rise.isAnimating && _rise.value == 0) {
      _rise.forward();
    }
  }

  @override
  void dispose() {
    _rise.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final glow = SdAccent.legible(c.brand, c.ink, ratio: 3, lighter: true);
    final rows = [
      _EventRow(Icons.support_agent_rounded, 'A visitor asks for a person', 'Live chat · now', glow, live: true),
      _EventRow(Icons.confirmation_number_rounded, 'Client replied on #4821', 'Sales · 2 min', glow),
      _EventRow(Icons.auto_awesome_rounded, 'AI drafted the answer', 'Ready for you to check', glow),
    ];
    return _Page(
      visual: ExcludeSemantics(
        child: SdInk(
          radius: 22,
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 8),
          child: Column(children: [
            for (var i = 0; i < rows.length; i++)
              AnimatedBuilder(
                animation: _rise,
                builder: (_, child) {
                  final t = Curves.easeOutCubic.transform(((_rise.value - i * 0.18) / 0.64).clamp(0.0, 1.0));
                  return Opacity(opacity: t, child: Transform.translate(offset: Offset(0, 14 * (1 - t)), child: child));
                },
                child: Column(children: [
                  if (i > 0) Divider(height: 1, color: c.ink3),
                  rows[i],
                ]),
              ),
          ]),
        ),
      ),
      lead: 'Your support desk, in your pocket.',
      rest: 'Chats, tickets, clients and invoices from your WHMCS.',
      body: 'The AI answers first. You step in when a client asks for a person, a ticket needs a reply, or a server needs a look.',
    );
  }
}

class _EventRow extends StatelessWidget {
  final IconData icon;
  final String title, meta;
  final Color glow;
  final bool live;
  const _EventRow(this.icon, this.title, this.meta, this.glow, {this.live = false});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 12),
      child: Row(children: [
        Container(
          width: 38,
          height: 38,
          decoration: BoxDecoration(color: glow.withAlpha(36), borderRadius: BorderRadius.circular(11)),
          child: Icon(icon, size: 20, color: glow),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: context.tt.titleSmall!.copyWith(color: c.cream), maxLines: 1, overflow: TextOverflow.ellipsis),
            const SizedBox(height: 2),
            Text(meta, style: context.tt.bodySmall!.copyWith(color: c.creamMute)),
          ]),
        ),
        if (live) Container(width: 8, height: 8, decoration: BoxDecoration(color: glow, shape: BoxShape.circle)),
      ]),
    );
  }
}

/// Page 2: how alerts behave, shown as the notification itself, then the three promises.
class _AlertsPage extends StatelessWidget {
  const _AlertsPage();

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    Widget promise(IconData icon, String title, String detail) => Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Icon(icon, size: 22, color: c.rust),
            const SizedBox(width: 14),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(title, style: context.tt.titleSmall),
                const SizedBox(height: 2),
                Text(detail, style: context.tt.bodySmall),
              ]),
            ),
          ]),
        );
    return _Page(
      visual: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        ExcludeSemantics(
          child: Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: c.surface,
              borderRadius: BorderRadius.circular(20),
              border: Border.all(color: c.line),
              boxShadow: const [BoxShadow(color: Color(0x1F141210), blurRadius: 28, offset: Offset(0, 12), spreadRadius: -10)],
            ),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Container(
                width: 34,
                height: 34,
                decoration: BoxDecoration(color: c.peach, shape: BoxShape.circle),
                child: const Center(child: SdMark(size: 22)),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('Sahdev · now', style: context.tt.labelSmall!.copyWith(color: c.mute)),
                  const SizedBox(height: 3),
                  Text('New ticket in Sales', style: context.tt.titleSmall),
                  const SizedBox(height: 2),
                  Text('#4822 · Domain transfer is stuck', style: context.tt.bodyMedium!.copyWith(color: c.mute)),
                ]),
              ),
            ]),
          ),
        ),
        const SizedBox(height: 16),
        SdPanel(children: [
          promise(Icons.do_not_disturb_on_outlined, 'Quiet when your phone is', 'Alerts follow Do Not Disturb and silent mode.'),
          promise(Icons.volume_up_outlined, 'Notification volume, not media', 'Pick a sound, or use your phone\'s own.'),
          promise(Icons.tune_rounded, 'Only what you want', 'Chats, tickets and each department: your choice.'),
        ]),
      ]),
      lead: 'Alerts that respect your phone.',
      rest: 'Change any of it later in Settings.',
      body: 'A request for a person can ring until you answer. Everything else sounds once.',
    );
  }
}

/// Page 3: a colour, chosen live; the whole page changes with it.
class _ColorPage extends StatelessWidget {
  const _ColorPage();

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final themeProv = context.watch<ThemeProvider>();
    final accent = themeProv.accent;
    return _Page(
      visual: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        const AccentPreview(),
        const SizedBox(height: 20),
        AccentSwatches(selected: accent, customColor: themeProv.customColor, onPick: themeProv.setAccent, size: 44),
        const SizedBox(height: 14),
        Wrap(spacing: 8, runSpacing: 8, children: [
          for (final a in SdAccent.multis)
            Semantics(
              button: true,
              inMutuallyExclusiveGroup: true,
              checked: accent.key == a.key,
              label: '${a.name}, a color for each tab',
              child: ExcludeSemantics(
                child: InkWell(
                  key: Key('get-started-${a.key}'),
                  borderRadius: BorderRadius.circular(999),
                  onTap: () {
                    HapticFeedback.selectionClick();
                    themeProv.setAccent(a);
                  },
                  child: AnimatedContainer(
                    duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 180),
                    padding: const EdgeInsets.fromLTRB(10, 8, 14, 8),
                    decoration: BoxDecoration(
                      color: c.surface,
                      borderRadius: BorderRadius.circular(999),
                      border: Border.all(color: accent.key == a.key ? c.fg : c.line2, width: accent.key == a.key ? 1.6 : 1),
                    ),
                    child: Row(mainAxisSize: MainAxisSize.min, children: [
                      SdAccentDots(a, size: 14),
                      const SizedBox(width: 8),
                      Text(a.name, style: context.tt.labelMedium),
                    ]),
                  ),
                ),
              ),
            ),
        ]),
      ]),
      lead: 'Make it yours.',
      rest: 'Sahdev orange, another color, or one for each tab.',
      body: 'Settings › Colors has more, including any custom color.',
    );
  }
}
