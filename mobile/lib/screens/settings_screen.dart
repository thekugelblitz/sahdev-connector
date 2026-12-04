import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../providers/auth_provider.dart';
import '../providers/theme_provider.dart';
import '../services/audio_service.dart';
import '../services/fcm_service.dart';
import '../services/system_settings.dart';
import '../ui/availability.dart';
import '../ui/sd_ui.dart';
import 'help_and_about_screen.dart';
import 'login_screen.dart';

/// Settings: who is signed in, whether alerts can reach this phone, which alerts,
/// how they sound, and how the app looks.
class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> with WidgetsBindingObserver {
  final AudioService _audio = AudioService();
  bool _notifySummons = true;
  bool _notifyVisitors = true;
  bool _notifyChats = true;
  bool _notifyTickets = true;
  bool _notifySystem = true;
  String _alertMode = AudioService().alertMode;
  bool _notificationsAllowed = true;
  bool? _batteryUnrestricted;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _loadPreferences();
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
        if (mounted) setState(() => _alertMode = _audio.alertMode);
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

  Future<void> _loadPreferences() async {
    final prefs = await SharedPreferences.getInstance();
    if (!mounted) return;
    setState(() {
      _notifySummons = prefs.getBool('pref_notify_summons') ?? true;
      _notifyVisitors = prefs.getBool('pref_notify_visitors') ?? true;
      _notifyChats = prefs.getBool('pref_notify_chats') ?? true;
      _notifyTickets = prefs.getBool('pref_notify_tickets') ?? true;
      _notifySystem = prefs.getBool('pref_notify_system') ?? true;
      _alertMode = prefs.getString('pref_alert_mode') ?? prefs.getString('alert_mode') ?? _audio.alertMode;
    });
  }

  Future<void> _setPref(String key, bool value) async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool(key, value);
  }

  Future<void> _setAlertMode(String mode) async {
    setState(() => _alertMode = mode);
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('pref_alert_mode', mode);
    await prefs.setString('alert_mode', mode);
    await _audio.setAlertMode(mode);
    if (mounted) await context.read<AuthProvider>().setAlertMode(mode);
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

  void _pickSound() {
    showSdSheet(
      context,
      expand: true,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setSheet) => ListView(
          controller: PrimaryScrollController.maybeOf(ctx),
          padding: EdgeInsets.fromLTRB(16, 0, 16, 20 + MediaQuery.paddingOf(ctx).bottom),
          children: [
            Text('Alert sound', style: ctx.tt.titleLarge),
            const SizedBox(height: 4),
            Text('Tap a sound to hear it and use it.', style: ctx.tt.bodySmall),
            const SizedBox(height: 12),
            SdPanel(children: [
              for (final s in AudioService.availableSounds)
                ListTile(
                  leading: Icon(
                    _audio.selectedSoundKey == s.key ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded,
                    color: _audio.selectedSoundKey == s.key ? ctx.sd.btn : ctx.sd.line2,
                  ),
                  title: Text(s.title),
                  subtitle: Text(s.description),
                  trailing: const Icon(Icons.play_arrow_rounded),
                  onTap: () async {
                    await _audio.setSoundKey(s.key);
                    setSheet(() {});
                    if (mounted) setState(() {});
                    await _audio.previewSound(s.key);
                  },
                ),
            ]),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final auth = context.watch<AuthProvider>();
    final themeProv = context.watch<ThemeProvider>();
    final host = Uri.tryParse(auth.baseUrl ?? '')?.host ?? '';
    final fcm = FcmService().fcmToken?.isNotEmpty == true;
    final sound =
        AudioService.availableSounds.firstWhere((s) => s.key == _audio.selectedSoundKey, orElse: () => AudioService.availableSounds.first);

    Widget toggle(String title, String sub, bool value, ValueChanged<bool> onChanged) =>
        SwitchListTile(value: value, onChanged: onChanged, title: Text(title), subtitle: Text(sub));

    Widget choices(List<(Object, String)> options, Object selected, ValueChanged<Object> onPick) => Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            for (final o in options)
              ChoiceChip(
                label: Text(o.$2),
                selected: selected == o.$1,
                onSelected: (_) => onPick(o.$1),
                labelStyle: context.tt.labelMedium!.copyWith(color: selected == o.$1 ? c.rust : c.fg),
              ),
          ],
        );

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
          const SdSectionTitle('Alert me about'),
          SdPanel(children: [
            toggle('Someone asks for a person', 'Visitor taps Talk to a person', _notifySummons, (v) {
              setState(() => _notifySummons = v);
              _setPref('pref_notify_summons', v);
            }),
            toggle('Messages in live chats', 'New messages from visitors', _notifyChats, (v) {
              setState(() => _notifyChats = v);
              _setPref('pref_notify_chats', v);
            }),
            toggle('Tickets', 'New tickets and client replies', _notifyTickets, (v) {
              setState(() => _notifyTickets = v);
              _setPref('pref_notify_tickets', v);
            }),
            toggle('New website visitors', 'Someone opens the chat window. Can be noisy.', _notifyVisitors, (v) {
              setState(() => _notifyVisitors = v);
              _setPref('pref_notify_visitors', v);
            }),
            toggle('AI and connection problems', 'When the AI cannot answer or WHMCS is unreachable', _notifySystem, (v) {
              setState(() => _notifySystem = v);
              _setPref('pref_notify_system', v);
            }),
          ]),
          const SdSectionTitle('When someone asks for a person'),
          RadioGroup<String>(
            groupValue: _alertMode,
            onChanged: (v) => _setAlertMode(v!),
            child: SdPanel(children: [
              const RadioListTile<String>(
                value: 'ringing',
                title: Text('Ring like a call'),
                subtitle: Text('Keeps ringing until you open the chat or silence it'),
              ),
              const RadioListTile<String>(
                value: 'chime',
                title: Text('One chime'),
                subtitle: Text('Plays once, then a normal notification'),
              ),
              ListTile(
                title: const Text('Sound'),
                subtitle: Text(sound.title),
                trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
                onTap: _pickSound,
              ),
            ]),
          ),
          if (_alertMode != 'chime') ...[
            const SdSectionTitle('How long it rings'),
            choices(
              const [(5, '5 s'), (10, '10 s'), (15, '15 s'), (30, '30 s'), (60, '1 min'), (0, 'Until I open it')],
              _audio.alertDurationSeconds,
              (v) async {
                await _audio.setAlertDuration(v as int);
                setState(() {});
              },
            ),
          ],
          const SdSectionTitle('Vibration'),
          choices(
            const [('heavy', 'Strong'), ('double', 'Double'), ('gentle', 'Gentle'), ('sos', 'SOS pattern'), ('none', 'Off')],
            _audio.vibrationPattern,
            (v) async {
              await _audio.setVibrationPattern(v as String);
              setState(() {});
            },
          ),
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
          const SizedBox(height: 24),
          SdPanel(children: [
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
