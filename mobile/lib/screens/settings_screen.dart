import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../features/cloud_chat/cloud_chat.dart';
import '../features/offline/offline_settings_screen.dart';
import '../providers/auth_provider.dart';
import '../providers/theme_provider.dart';
import '../services/app_lock.dart';
import '../services/audio_service.dart';
import '../services/fcm_service.dart';
import '../services/home_widgets.dart';
import '../services/system_settings.dart';
import '../ui/app_update.dart';
import '../ui/availability.dart';
import '../ui/sd_ui.dart';
import 'color_settings_screen.dart';
import 'help_and_about_screen.dart';
import 'notification_settings_screen.dart';
import 'login_screen.dart';

/// Settings: who is signed in, whether alerts can reach this phone, the way in to notification
/// choices, and how the app looks.
class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> with WidgetsBindingObserver {
  final AudioService _audio = AudioService();
  bool _notificationsAllowed = true;
  bool? _batteryUnrestricted;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _checkSystem();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    // Coming back from Android settings: show what changed there.
    if (state == AppLifecycleState.resumed) {
      _checkSystem();
      _audio.reloadPreferences().then((_) {
        if (mounted) setState(() {});
      });
    }
  }

  Future<void> _checkSystem() async {
    final allowed = await SystemSettings.notificationsAllowed();
    final battery = await SystemSettings.batteryUnrestricted();
    if (mounted) {
      setState(() {
        _notificationsAllowed = allowed;
        _batteryUnrestricted = battery;
      });
    }
  }

  Future<void> _disconnect(AuthProvider auth) async {
    final host = Uri.tryParse(auth.baseUrl ?? '')?.host ?? 'WHMCS';
    final ok = await showSdConfirm(
      context,
      title: 'Disconnect this phone?',
      message: 'It stops getting chats and alerts from $host. You can pair it again from the WHMCS Live Console.',
      confirmLabel: 'Disconnect',
      destructive: true,
    );
    if (!ok || !mounted) return;
    await auth.logout();
    if (mounted) {
      Navigator.of(context).pushAndRemoveUntil(MaterialPageRoute(builder: (_) => const LoginScreen()), (_) => false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final auth = context.watch<AuthProvider>();
    final themeProv = context.watch<ThemeProvider>();
    final host = Uri.tryParse(auth.baseUrl ?? '')?.host ?? '';
    final fcm = FcmService().fcmToken?.isNotEmpty == true;
    return Scaffold(
      appBar: AppBar(toolbarHeight: 64, title: const Text('Settings')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 32),
        children: [
          SdPanel(children: [
            Padding(
              padding: const EdgeInsets.all(16),
              child: Row(children: [
                SdAvatar(auth.adminUser?.name ?? 'Staff', email: auth.adminUser?.email, size: 52, ink: true),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(auth.adminUser?.name ?? 'Staff', style: context.tt.titleMedium),
                    if ((auth.adminUser?.email ?? '').isNotEmpty) Text(auth.adminUser!.email, style: SdText.mono(context)),
                    if (host.isNotEmpty) Text(host, style: SdText.mono(context)),
                  ]),
                ),
              ]),
            ),
            const SdAvailabilityTile(),
            // Sahdev Chat on Cloud, kept apart from the WHMCS pairing; this switches the app to it.
            ListTile(
              key: const Key('open-cloud-chat'),
              leading: const Icon(Icons.forum_outlined),
              title: const Text('Sahdev Chat'),
              subtitle: const Text('Website chats on Sahdev Cloud, without WHMCS'),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => CloudChat.open(context),
            ),
          ]),
          const SdSectionTitle('Can alerts reach this phone?'),
          SdPanel(children: [
            _StatusRow(
              title: 'Notifications',
              ok: _notificationsAllowed,
              okText: 'On',
              badText: 'Off',
              detail: _notificationsAllowed ? null : 'Android is blocking Sahdev alerts.',
              action: _notificationsAllowed ? null : 'Turn on',
              onAction: () async {
                await SystemSettings.requestNotifications(openSettingsIfDenied: true);
                _checkSystem();
              },
            ),
            _StatusRow(
              title: 'Background use',
              ok: _batteryUnrestricted ?? true,
              okText: 'Unrestricted',
              badText: 'Limited',
              warnOnly: true,
              detail: _batteryUnrestricted == false ? 'Battery saver can delay alerts while the phone is locked.' : null,
              action: _batteryUnrestricted == false ? 'Allow' : null,
              onAction: SystemSettings.openBatterySettings,
            ),
            _StatusRow(
                title: 'Push service',
                ok: fcm,
                okText: 'Connected',
                badText: 'Not set up',
                warnOnly: true,
                detail: fcm ? null : 'Alerts still arrive while the app is open; closed-app alerts need push.'),
          ]),
          const SdSectionTitle('Notifications'),
          SdPanel(children: [
            ListTile(
              key: const Key('open-notification-settings'),
              leading: const Icon(Icons.notifications_none_rounded),
              title: const Text('Notifications'),
              subtitle: Text('What alerts you, ticket departments, sounds · ${_audio.alertMode == 'chime' ? 'requests sound once' : 'requests ring'}'),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => Navigator.of(context)
                  .push(MaterialPageRoute(builder: (_) => const NotificationSettingsScreen()))
                  .then((_) => _audio.reloadPreferences().then((_) => mounted ? setState(() {}) : null)),
            ),
            ListTile(
              key: const Key('open-offline-settings'),
              leading: const Icon(Icons.cloud_off_rounded),
              title: const Text('Offline mode'),
              subtitle: const Text('Read recent tickets and write replies without a connection'),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const OfflineSettingsScreen())),
            ),
          ]),
          const SdSectionTitle('Security'),
          const _AppLockPanel(),
          const SdSectionTitle('Home-screen widgets'),
          const _WidgetPrivacyPanel(),
          const SdSectionTitle('Appearance'),
          SegmentedButton<String>(
            showSelectedIcon: false,
            segments: const [
              ButtonSegment(value: 'system', label: Text('System')),
              ButtonSegment(value: 'light', label: Text('Light')),
              ButtonSegment(value: 'dark', label: Text('Dark')),
              ButtonSegment(value: 'amoled', label: Text('AMOLED')),
            ],
            selected: {themeProv.currentTheme},
            onSelectionChanged: (s) => themeProv.setTheme(s.first),
          ),
          if (themeProv.currentTheme == 'amoled')
            Padding(
              padding: const EdgeInsets.fromLTRB(4, 8, 4, 0),
              child: Text('Pure black backgrounds: OLED pixels switch off, which saves battery.', style: context.tt.bodySmall),
            ),
          if (themeProv.currentTheme == 'system') ...[
            const SizedBox(height: 8),
            SdPanel(children: [
              SwitchListTile(
                value: themeProv.trueBlack,
                onChanged: themeProv.setTrueBlack,
                title: const Text('Pure black when the phone is dark'),
                subtitle: const Text('Uses AMOLED instead of Dark at night'),
              ),
            ]),
          ],
          const SizedBox(height: 8),
          SdPanel(children: [
            SwitchListTile(
              key: const Key('glass'),
              value: themeProv.glass,
              onChanged: themeProv.setGlass,
              title: const Text('Frosted glass'),
              subtitle: const Text('See-through top and bottom bars. Turn off on slow phones.'),
            ),
          ]),
          const SizedBox(height: 8),
          SdPanel(children: [
            ListTile(
              key: const Key('open-colors'),
              leading: Icon(Icons.palette_outlined, color: c.rust),
              title: const Text('Colors'),
              subtitle: Text(themeProv.accent.name),
              trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                SdAccentDots(themeProv.accent, size: 14),
                const SizedBox(width: 4),
                Icon(Icons.chevron_right_rounded, color: c.mute),
              ]),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ColorSettingsScreen())),
            ),
          ]),
          const SizedBox(height: 24),
          SdPanel(children: [
            const AppUpdateTile(),
            ListTile(
              leading: const Icon(Icons.help_outline_rounded),
              title: const Text('Help and privacy'),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const HelpAndAboutScreen())),
            ),
          ]),
          const SizedBox(height: 16),
          OutlinedButton(
            onPressed: () => _disconnect(auth),
            style: OutlinedButton.styleFrom(foregroundColor: c.bad, minimumSize: const Size.fromHeight(52)),
            child: const Text('Disconnect this phone'),
          ),
        ],
      ),
    );
  }
}

/// Settings > Security: lock the app with fingerprint, face or phone PIN, and after how long away.
class _AppLockPanel extends StatefulWidget {
  const _AppLockPanel();

  @override
  State<_AppLockPanel> createState() => _AppLockPanelState();
}

class _AppLockPanelState extends State<_AppLockPanel> {
  final AppLock _lock = AppLock.instance;
  bool? _available;

  @override
  void initState() {
    super.initState();
    _lock.addListener(_changed);
    _lock.available().then((v) => mounted ? setState(() => _available = v) : null);
  }

  @override
  void dispose() {
    _lock.removeListener(_changed);
    super.dispose();
  }

  void _changed() => mounted ? setState(() {}) : null;

  static String _delayLabel(int m) => m == 0 ? 'Right away' : '$m min';

  @override
  Widget build(BuildContext context) {
    final can = _available ?? false;
    return SdPanel(children: [
      SwitchListTile(
        key: const Key('app-lock-switch'),
        value: _lock.enabled,
        onChanged: can || _lock.enabled ? (on) => _lock.setEnabled(on) : null,
        secondary: const Icon(Icons.fingerprint_rounded),
        title: const Text('Lock with fingerprint'),
        subtitle: Text(_available == false
            ? 'Set a screen lock on this phone first.'
            : 'Fingerprint, face or phone PIN to open Sahdev. Hides tickets in recent apps and blocks screenshots.'),
      ),
      if (_lock.enabled)
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Lock after leaving the app', style: context.tt.bodyMedium),
            const SizedBox(height: 8),
            SegmentedButton<int>(
              key: const Key('app-lock-delay'),
              showSelectedIcon: false,
              segments: [for (final m in AppLock.delays) ButtonSegment(value: m, label: Text(_delayLabel(m)))],
              selected: {_lock.delayMinutes},
              onSelectionChanged: (s) => _lock.setDelay(s.first),
            ),
          ]),
        ),
    ]);
  }
}

/// Settings > Home-screen widgets: anyone holding the phone sees the home screen.
class _WidgetPrivacyPanel extends StatefulWidget {
  const _WidgetPrivacyPanel();

  @override
  State<_WidgetPrivacyPanel> createState() => _WidgetPrivacyPanelState();
}

class _WidgetPrivacyPanelState extends State<_WidgetPrivacyPanel> {
  bool _hide = false;

  @override
  void initState() {
    super.initState();
    SharedPreferences.getInstance().then((p) => mounted ? setState(() => _hide = p.getBool(HomeWidgets.hideNumbersKey) ?? false) : null);
  }

  Future<void> _set(bool on) async {
    setState(() => _hide = on);
    await (await SharedPreferences.getInstance()).setBool(HomeWidgets.hideNumbersKey, on);
    await HomeWidgets.render();
  }

  @override
  Widget build(BuildContext context) {
    return SdPanel(children: [
      SwitchListTile(
        key: const Key('widgets-hide-numbers'),
        value: _hide,
        onChanged: _set,
        secondary: const Icon(Icons.widgets_outlined),
        title: const Text('Hide numbers on widgets'),
        subtitle: const Text('Widgets show no counts, waits or incident names. While the app lock is on they already leave out incident names.'),
      ),
    ]);
  }
}

class _StatusRow extends StatelessWidget {
  final String title;
  final bool ok;
  final String okText;
  final String badText;
  final bool warnOnly;
  final String? detail;
  final String? action;
  final VoidCallback? onAction;

  const _StatusRow({
    required this.title,
    required this.ok,
    required this.okText,
    required this.badText,
    this.warnOnly = false,
    this.detail,
    this.action,
    this.onAction,
  });

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 12, 12, 12),
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Text(title, style: context.tt.bodyLarge!.copyWith(fontWeight: FontWeight.w500)),
              const SizedBox(width: 8),
              SdPill(ok ? okText : badText, tone: ok ? SdTone.ok : (warnOnly ? SdTone.warn : SdTone.bad)),
            ]),
            if (detail != null) ...[
              const SizedBox(height: 4),
              Text(detail!, style: context.tt.bodySmall),
            ],
          ]),
        ),
        if (action != null) ...[
          const SizedBox(width: 8),
          OutlinedButton(
            onPressed: onAction,
            style: OutlinedButton.styleFrom(
                minimumSize: const Size(48, 40), padding: const EdgeInsets.symmetric(horizontal: 14), textStyle: context.tt.labelMedium),
            child: Text(action!),
          ),
        ],
      ]),
    );
  }
}
