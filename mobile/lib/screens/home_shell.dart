import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/app_info.dart';
import '../providers/auth_provider.dart';
import '../providers/queue_provider.dart';
import '../providers/theme_provider.dart';
import '../providers/ticket_provider.dart';
import '../services/app_updater.dart';
import '../services/notification_router.dart';
import '../services/system_settings.dart';
import '../ui/app_update.dart';
import '../ui/sd_ui.dart';
import 'clients_screen.dart';
import 'invoices_screen.dart';
import 'queue_screen.dart';
import 'services_screen.dart';
import 'tickets_screen.dart';
import '../features/copilot/copilot_orb.dart';
import '../features/copilot/copilot_screen.dart';

/// Five destinations (Material allows at most five on a phone). Settings lives behind
/// the account avatar on every main screen. Tab 0 and 1 stay Chats and Tickets:
/// notification routing depends on those numbers.
class HomeShell extends StatefulWidget {
  final int initialTab;
  final bool justPaired;

  const HomeShell({super.key, this.initialTab = 0, this.justPaired = false});

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> with WidgetsBindingObserver, SingleTickerProviderStateMixin {
  // A new tab fades in and rises a few pixels; the tabs keep their state in the IndexedStack.
  late final AnimationController _tabIn = AnimationController(vsync: this, duration: const Duration(milliseconds: 260), value: 1);
  late final _tabFade = CurvedAnimation(parent: _tabIn, curve: Curves.easeOut);
  late final _tabRise = Tween(begin: const Offset(0, 0.012), end: Offset.zero).animate(CurvedAnimation(parent: _tabIn, curve: Curves.easeOutCubic));

  /// The orb in the bottom bar: Copilot, the same assistant as in the WHMCS admin area.
  void _openCopilot() {
    HapticFeedback.lightImpact();
    Navigator.of(context).push(copilotRoute());
  }

  void _go(int i) {
    if (i == _currentIndex) return;
    setState(() => _currentIndex = i);
    if (!context.reduceMotion) _tabIn.forward(from: 0);
  }

  static const _askedKey = 'sdv_alerts_primer_shown';
  late int _currentIndex;
  AppUpdate? _update;
  DateTime _updateCheckedAt = DateTime(2000);
  String? _oldConnector; // the WHMCS connector version, when it is older than this build needs

  final List<Widget> _pages = const [
    QueueScreen(),
    TicketsScreen(),
    ClientsScreen(),
    ServicesScreen(),
    InvoicesScreen(),
  ];

  @override
  void initState() {
    super.initState();
    _currentIndex = widget.initialTab.clamp(0, _pages.length - 1);

    NotificationRouter.onSwitchTab = (tabIndex) {
      if (mounted && tabIndex >= 0 && tabIndex < _pages.length) {
        _go(tabIndex);
      }
    };
    NotificationRouter.isShellReady = true;
    WidgetsBinding.instance.addObserver(this);

    WidgetsBinding.instance.addPostFrameCallback((_) {
      NotificationRouter.checkAndRoutePending(context);
      _maybeAskForAlerts();
      _checkForUpdate();
    });
  }

  /// At start, and when the app comes back after six hours: Sahdev Cloud says which app version is newest.
  Future<void> _checkForUpdate() async {
    _updateCheckedAt = DateTime.now();
    final auth = context.read<AuthProvider>();
    await auth.refreshCompany();
    final update = await AppUpdater.offer(auth.appUpdateRaw);
    final old = connectorTooOld(auth.connectorVersion) ? auth.connectorVersion : null;
    if (mounted && (update != _update || old != _oldConnector)) {
      setState(() {
        _update = update;
        _oldConnector = old;
      });
    }
  }

  // Staff keep the app open for days, so a check at start alone would miss most releases.
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && DateTime.now().difference(_updateCheckedAt) > const Duration(hours: 6)) {
      _checkForUpdate();
    }
  }

  @override
  void dispose() {
    _tabIn.dispose();
    WidgetsBinding.instance.removeObserver(this);
    NotificationRouter.onSwitchTab = null;
    NotificationRouter.isShellReady = false;
    super.dispose();
  }

  /// Explain alerts once, then show Android's own notification prompt.
  Future<void> _maybeAskForAlerts() async {
    final prefs = await SharedPreferences.getInstance();
    if (prefs.getBool(_askedKey) == true && !widget.justPaired) return;
    if (await SystemSettings.notificationsAllowed()) return;
    await prefs.setBool(_askedKey, true);
    if (!mounted) return;
    await showSdSheet(context, builder: (_) => const _AlertsPrimer());
  }

  @override
  Widget build(BuildContext context) {
    final queue = context.watch<QueueProvider>();
    final ticket = context.watch<TicketProvider>();
    final c = context.sd;
    final themeProv = context.watch<ThemeProvider>();
    final dark = Theme.of(context).brightness == Brightness.dark;
    final multi = themeProv.accent.isMulti;
    // A multi-colour accent gives each tab its own colour: its screen, its icon and the indicator.
    final tabs = [for (var i = 0; i < _pages.length; i++) themeProv.tabColors(i, dark: dark)];
    Color? idle(int i) => multi ? Color.lerp(c.mute, tabs[i].rust, 0.5) : null;

    final urgent = queue.urgentSummonsCount;
    final awaiting = ticket.counts['awaiting_reply'] ?? (ticket.counts['customer_reply'] ?? 0);

    Widget badge(IconData icon, int n, {bool urgentTone = true, Color? color}) => Badge(
          isLabelVisible: n > 0,
          label: AnimatedSwitcher(
            duration: const Duration(milliseconds: 200),
            transitionBuilder: (child, a) => ScaleTransition(scale: a, child: child),
            child: Text(n > 99 ? "99+" : "$n", key: ValueKey(n)),
          ),
          backgroundColor: urgentTone ? c.bad : c.fg,
          textColor: urgentTone ? c.onBad : c.paper,
          child: Icon(icon, color: color),
        );

    return PopScope(
      canPop: _currentIndex == 0,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) _go(0);
      },
      child: Scaffold(
        // Lists run on under the frosted bar; each list adds the bar's height to its bottom padding.
        extendBody: SdGlass.on(context),
        body: Column(children: [
          if (_update != null)
            AppUpdateBanner(update: _update!)
          else if (_oldConnector != null)
            ConnectorNoticeBanner(version: _oldConnector!),
          Expanded(
            // Builder: read MediaQuery below this Scaffold, where the frosted bar's height is in the bottom
            // padding (extendBody). The shell's own context lacks it, which left the tabs' New ticket
            // button and last rows behind the bar.
            child: Builder(builder: (context) => MediaQuery.removePadding(
              context: context,
              removeTop: _update != null || _oldConnector != null, // the banner already sits below the status bar
              child: FadeTransition(
                opacity: _tabFade,
                child: SlideTransition(
                  position: _tabRise,
                  child: IndexedStack(index: _currentIndex, children: [
                for (var i = 0; i < _pages.length; i++) Theme(data: themeProv.tabTheme(i, dark: dark), child: _pages[i]),
              ]),
                ),
              ),
            )),
          ),
        ]),
        bottomNavigationBar: SdGlass(
          color: c.nav,
          child: DecoratedBox(
            decoration: BoxDecoration(border: Border(top: BorderSide(color: c.line))),
            // New ticket lives in the bar itself, the same on every tab, so the bar never shifts.
            child: Row(children: [
              Expanded(
            child: NavigationBar(
              animationDuration: const Duration(milliseconds: 260), // Flutter's 500 ms lags behind the tab
              backgroundColor: Colors.transparent,
              selectedIndex: _currentIndex,
              indicatorColor: tabs[_currentIndex].peach,
              onDestinationSelected: (i) {
                HapticFeedback.selectionClick();
                _go(i);
              },
              destinations: [
                NavigationDestination(
                  icon: badge(Icons.chat_bubble_outline_rounded, urgent, color: idle(0)),
                  selectedIcon: badge(Icons.chat_bubble_rounded, urgent, color: tabs[0].rust),
                  label: 'Chats',
                  tooltip: urgent > 0 ? 'Chats, $urgent waiting for a person' : 'Chats',
                ),
                NavigationDestination(
                  icon: badge(Icons.confirmation_number_outlined, awaiting, urgentTone: false, color: idle(1)),
                  selectedIcon: badge(Icons.confirmation_number_rounded, awaiting, urgentTone: false, color: tabs[1].rust),
                  label: 'Tickets',
                  tooltip: awaiting > 0 ? 'Tickets, $awaiting awaiting reply' : 'Tickets',
                ),
                NavigationDestination(
                  icon: Icon(Icons.people_outline_rounded, color: idle(2)),
                  selectedIcon: Icon(Icons.people_rounded, color: tabs[2].rust),
                  label: 'Clients',
                ),
                NavigationDestination(
                  icon: Icon(Icons.dns_outlined, color: idle(3)),
                  selectedIcon: Icon(Icons.dns_rounded, color: tabs[3].rust),
                  label: 'Services',
                ),
                NavigationDestination(
                  icon: Icon(Icons.receipt_long_outlined, color: idle(4)),
                  selectedIcon: Icon(Icons.receipt_long_rounded, color: tabs[4].rust),
                  label: 'Invoices',
                ),
              ],
            ),
              ),
              Padding(
                padding: EdgeInsets.only(right: 12, bottom: MediaQuery.paddingOf(context).bottom),
                child: Semantics(
                  button: true,
                  label: 'Sahdev, your AI engineer',
                  child: Tooltip(
                    message: 'Sahdev, your AI engineer',
                    child: SdPress(
                      key: const Key('copilot-orb'),
                      onTap: _openCopilot,
                      child: const Padding(padding: EdgeInsets.all(4), child: CopilotOrb(size: 40)),
                    ),
                  ),
                ),
              ),
            ]),
          ),
        ),
      ),
    );
  }
}

class _AlertsPrimer extends StatelessWidget {
  const _AlertsPrimer();

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(24, 0, 24, 20),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Container(
            width: 52,
            height: 52,
            alignment: Alignment.center,
            decoration: BoxDecoration(color: c.peach, shape: BoxShape.circle),
            child: Icon(Icons.notifications_active_outlined, color: c.rust),
          ),
          const SizedBox(height: 16),
          Text('Know when someone needs you', style: context.tt.titleLarge),
          const SizedBox(height: 8),
          Text(
            'Sahdev alerts you when a visitor asks for a person and when clients reply to tickets. '
            'You can choose which alerts you get in Settings.',
            style: context.tt.bodyLarge!.copyWith(color: c.mute),
          ),
          const SizedBox(height: 24),
          FilledButton(
            onPressed: () async {
              final nav = Navigator.of(context);
              await SystemSettings.requestNotifications();
              nav.pop();
            },
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
            child: const Text('Turn on alerts'),
          ),
          const SizedBox(height: 4),
          TextButton(
            style: TextButton.styleFrom(foregroundColor: c.mute, minimumSize: const Size.fromHeight(48)),
            onPressed: () => Navigator.of(context).pop(),
            child: const Text('Not now'),
          ),
        ]),
      ),
    );
  }
}
