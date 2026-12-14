import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../providers/auth_provider.dart';
import '../services/audio_service.dart';
import '../services/incident_sounds.dart';
import '../services/notification_prefs.dart';
import '../services/notification_service.dart';
import '../services/system_settings.dart';
import '../ui/sd_ui.dart';
import 'incident_alert_sounds.dart';

/// Settings › Notifications: which alerts come to this phone, from which ticket departments, with
/// which sounds, and how a request for a person rings. Every change is sent to WHMCS at once, so
/// alerts shown while the app is closed follow it too (connector 6.9.2+).
class NotificationSettingsScreen extends StatefulWidget {
  const NotificationSettingsScreen({super.key});

  @override
  State<NotificationSettingsScreen> createState() => _NotificationSettingsScreenState();
}

class _NotificationSettingsScreenState extends State<NotificationSettingsScreen> with WidgetsBindingObserver {
  final _audio = AudioService();
  final Map<String, bool> _on = {};
  Set<int> _departmentsOff = {};
  List<Map<String, dynamic>> _departments = [];
  bool _serverApplies = false;
  bool _synced = false;
  bool _offline = false;
  bool _syncing = false;
  String? _quiet;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _load().then((_) => _sync());
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _readQuiet();
  }

  Future<void> _readQuiet() async {
    final quiet = await SystemSettings.quietMode();
    if (mounted) setState(() => _quiet = quiet);
  }

  Future<void> _load() async {
    await _audio.reloadPreferences();
    await IncidentSounds.reload();
    final on = {
      for (final k in NotificationPrefs.kinds) k.key: await NotificationPrefs.isOn(k.key),
      for (final k in [NotificationPrefs.sendDraft, NotificationPrefs.hideOnLockScreen]) k: await NotificationPrefs.isOn(k),
    };
    final off = await NotificationPrefs.departmentsOff();
    final departments = await NotificationPrefs.departments();
    final applies = await NotificationPrefs.serverApplies();
    final quiet = await SystemSettings.quietMode();
    if (!mounted) return;
    setState(() {
      _on
        ..clear()
        ..addAll(on);
      _departmentsOff = off;
      _departments = departments;
      _serverApplies = applies;
      _quiet = quiet;
    });
  }

  /// Sends the choices to WHMCS and reads back the admin's ticket departments.
  Future<void> _sync() async {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() => _syncing = true);
    final result = await NotificationPrefs.sync(baseUrl: auth.baseUrl!, token: auth.token!);
    final departments = await NotificationPrefs.departments();
    final applies = await NotificationPrefs.serverApplies();
    if (!mounted) return;
    setState(() {
      _syncing = false;
      _synced = result != null;
      _offline = result == null;
      _departments = departments;
      _serverApplies = applies;
    });
  }

  Future<void> _setKind(String kind, bool on) async {
    setState(() => _on[kind] = on);
    await NotificationPrefs.setOn(kind, on);
    if (kind == NotificationPrefs.hideOnLockScreen) NotificationService.hideOnLockScreen = on;
    _sync();
  }

  Future<void> _setDepartment(int id, bool on) async {
    setState(() => on ? _departmentsOff.remove(id) : _departmentsOff.add(id));
    await NotificationPrefs.setDepartment(id, on);
    _sync();
  }

  Future<void> _setAlertMode(String mode) async {
    await _audio.setAlertMode(mode);
    if (mounted) await context.read<AuthProvider>().setAlertMode(mode);
    if (mounted) setState(() {});
  }

  void _pickSound({required bool ring}) {
    showSdSheet(
      context,
      expand: true,
      builder: (ctx) => StatefulBuilder(builder: (ctx, setSheet) {
        final selected = ring ? _audio.selectedSoundKey : _audio.messageSoundKey;
        final silent = _quiet == 'dnd' || _quiet == 'silent' || _quiet == 'vibrate';
        return ListView(
          controller: PrimaryScrollController.maybeOf(ctx),
          padding: EdgeInsets.fromLTRB(16, 0, 16, 20 + MediaQuery.paddingOf(ctx).bottom),
          children: [
            Text(ring ? 'Ring when someone asks for a person' : 'Sound for chats and tickets', style: ctx.tt.titleLarge),
            const SizedBox(height: 4),
            Text(
              silent ? 'Your phone is ${_quietWords(_quiet)}, so the previews are silent too.' : 'Tap a sound to hear it and use it.',
              style: ctx.tt.bodySmall,
            ),
            const SizedBox(height: 12),
            SdPanel(children: [
              for (final s in AudioService.availableSounds)
                ListTile(
                  key: Key('sound-${ring ? 'ring' : 'message'}-${s.key}'),
                  leading: Icon(
                    selected == s.key ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded,
                    color: selected == s.key ? ctx.sd.btn : ctx.sd.line2,
                  ),
                  title: Text(s.title),
                  subtitle: Text(s.description),
                  trailing: Icon(s.isPhoneDefault ? Icons.phone_android_rounded : Icons.play_arrow_rounded, color: ctx.sd.mute),
                  onTap: () async {
                    ring ? await _audio.setSoundKey(s.key) : await _audio.setMessageSoundKey(s.key);
                    setSheet(() {});
                    if (mounted) setState(() {});
                    _audio.previewSound(s.key);
                    _sync();
                  },
                ),
            ]),
          ],
        );
      }),
    );
  }

  static String _quietWords(String? quiet) => switch (quiet) {
        'dnd' => 'in Do Not Disturb',
        'silent' => 'on silent',
        'vibrate' => 'on vibrate',
        _ => 'quiet',
      };

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final ticketsOn = (_on['new_tickets'] ?? true) || (_on['ticket_replies'] ?? true);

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
      appBar: AppBar(toolbarHeight: 64, title: const Text('Notifications')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 32),
        children: [
          _QuietCard(quiet: _quiet),
          const SdSectionTitle('Alert me about'),
          SdPanel(children: [
            for (final k in NotificationPrefs.kinds)
              SwitchListTile(
                key: Key('notify-${k.key}'),
                value: _on[k.key] ?? true,
                onChanged: (v) => _setKind(k.key, v),
                title: Text(k.title),
                subtitle: Text(k.detail),
              ),
          ]),
          const SdSectionTitle('Lock screen and quick replies'),
          SdPanel(children: [
            SwitchListTile(
              key: const Key('notify-hide-on-lock-screen'),
              value: _on[NotificationPrefs.hideOnLockScreen] ?? false,
              onChanged: (v) => _setKind(NotificationPrefs.hideOnLockScreen, v),
              title: const Text('Hide details on lock screen'),
              subtitle: const Text('Notifications show only what kind of alert it is. Open Sahdev to read it.'),
            ),
            SwitchListTile(
              key: const Key('notify-send-draft'),
              value: _on[NotificationPrefs.sendDraft] ?? false,
              onChanged: (v) => _setKind(NotificationPrefs.sendDraft, v),
              title: const Text('Show Send draft button'),
              subtitle: const Text('When Autopilot writes a draft reply, its alert shows the draft with Send draft. '
                  'Sending asks you to unlock, then waits 10 s so you can undo.'),
            ),
          ]),
          if (_on['incidents'] ?? true) ...[
            const SdSectionTitle('Incident alerts'),
            IncidentAlertsSection(
              connectorVersion: context.watch<AuthProvider>().connectorVersion,
              onChanged: () {
                if (mounted) setState(() {});
                _sync();
              },
            ),
            // App 2.2.21 (incidents only since 2.2.23): rounds of the beeps for a new incident, a server
            // warning and a colleague asking for help; help asks also ring through Do Not Disturb.
            const SdSectionTitle('Ring again if nobody answers'),
            choices(
              const [(1, 'Off'), (2, '2 rounds'), (3, '3 rounds')],
              _audio.repeatRounds,
              (v) async {
                await _audio.setRepeatRounds(v as int);
                setState(() {});
              },
            ),
            if (_audio.repeatRounds > 1) ...[
              const SizedBox(height: 12),
              choices(
                const [(1, '1 min apart'), (2, '2 min apart'), (5, '5 min apart')],
                _audio.repeatGapMinutes,
                (v) async {
                  await _audio.setRepeatGapMinutes(v as int);
                  setState(() {});
                },
              ),
            ],
            Padding(
              padding: const EdgeInsets.fromLTRB(4, 8, 4, 0),
              child: Text(
                  'For a new incident, a server warning or a colleague asking for your help on an incident. '
                  'Stops once you open or swipe away the alert. In Do Not Disturb only a colleague asking for '
                  'your help rings; the rest stay silent.',
                  style: context.tt.bodySmall),
            ),
          ],
          SdSectionTitle(
            'Ticket departments',
            trailing: _syncing ? SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: c.mute)) : null,
          ),
          if (_offline && _departments.isEmpty)
            const _Note(
              icon: Icons.cloud_off_outlined,
              text: 'Could not reach WHMCS. Your choices are kept on this phone and sent when it connects again.',
            )
          else if (_synced && !_serverApplies)
            const _Note(
              icon: Icons.update_rounded,
              text: 'Update Sahdev on your WHMCS to 6.9.2 or later to choose departments. Until then these choices '
                  'only apply while the app is open.',
            )
          else if (_departments.isEmpty)
            _Note(
              icon: Icons.inbox_outlined,
              text: _synced
                  ? 'You are in no ticket departments in WHMCS, so ticket alerts do not come to this phone.'
                  : 'Loading your departments from WHMCS…',
            )
          else
            SdPanel(children: [
              for (final d in _departments)
                SwitchListTile(
                  key: Key('notify-dept-${d['id']}'),
                  value: !_departmentsOff.contains(d['id']),
                  onChanged: ticketsOn ? (v) => _setDepartment((d['id'] as num).toInt(), v) : null,
                  title: Text('${d['name']}'),
                ),
            ]),
          const SdSectionTitle('Sounds'),
          SdPanel(children: [
            ListTile(
              key: const Key('pick-message-sound'),
              leading: const Icon(Icons.notifications_none_rounded),
              title: const Text('Chats, tickets and the rest'),
              subtitle: Text(AudioService.soundFor(_audio.messageSoundKey).title),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => _pickSound(ring: false),
            ),
            ListTile(
              key: const Key('pick-ring-sound'),
              leading: const Icon(Icons.ring_volume_outlined),
              title: const Text('Someone asks for a person'),
              subtitle: Text(AudioService.soundFor(_audio.selectedSoundKey).title),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => _pickSound(ring: true),
            ),
          ]),
          Padding(
            padding: const EdgeInsets.fromLTRB(4, 8, 4, 0),
            child: Text('Sounds play at your phone\'s notification volume, not the media volume.', style: context.tt.bodySmall),
          ),
          const SdSectionTitle('When someone asks for a person'),
          RadioGroup<String>(
            groupValue: _audio.alertMode,
            onChanged: (v) => _setAlertMode(v!),
            child: const SdPanel(children: [
              RadioListTile<String>(
                value: 'ringing',
                title: Text('Ring like a call'),
                subtitle: Text('Keeps ringing until you open the chat, or for the time below'),
              ),
              RadioListTile<String>(
                value: 'chime',
                title: Text('Sound once'),
                subtitle: Text('Like any other notification'),
              ),
            ]),
          ),
          if (_audio.alertMode != 'chime') ...[
            const SizedBox(height: 12),
            choices(
              const [(5, '5 s'), (10, '10 s'), (15, '15 s'), (30, '30 s'), (60, '1 min'), (0, 'Until I open it')],
              _audio.alertDurationSeconds,
              (v) async {
                await _audio.setAlertDuration(v as int);
                setState(() {});
              },
            ),
          ],
          const SdSectionTitle('Vibration while it rings'),
          choices(
            const [('heavy', 'Strong'), ('double', 'Double'), ('gentle', 'Gentle'), ('sos', 'SOS'), ('none', 'Off')],
            _audio.vibrationPattern,
            (v) async {
              await _audio.setVibrationPattern(v as String);
              setState(() {});
            },
          ),
          const SizedBox(height: 24),
          OutlinedButton.icon(
            onPressed: SystemSettings.openNotificationSettings,
            icon: const Icon(Icons.open_in_new_rounded, size: 18),
            label: const Text('Android settings for Sahdev alerts'),
            style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          ),
        ],
      ),
    );
  }
}

/// How the phone's own mode shapes alerts right now. Normal mode needs no card.
class _QuietCard extends StatelessWidget {
  final String? quiet;
  const _QuietCard({required this.quiet});

  @override
  Widget build(BuildContext context) {
    final (IconData icon, String title, String text)? card = switch (quiet) {
      'dnd' => (
          Icons.do_not_disturb_on_outlined,
          'Do Not Disturb is on',
          'Sahdev stays silent until it ends; alerts still wait in the notification shade. To let urgent ones through, '
              'allow them in Android\'s Do Not Disturb settings.'
        ),
      'silent' => (Icons.volume_off_outlined, 'Your phone is on silent', 'Alerts arrive without sound or vibration.'),
      'vibrate' => (Icons.vibration_rounded, 'Your phone is on vibrate', 'Alerts vibrate without sound.'),
      _ => null,
    };
    if (card == null) return const SizedBox(height: 4);
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: Container(
        padding: const EdgeInsets.fromLTRB(16, 14, 16, 14),
        decoration: BoxDecoration(color: c.warnSoft, borderRadius: BorderRadius.circular(14)),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(card.$1, color: c.warn, size: 22),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(card.$2, style: context.tt.titleSmall!.copyWith(color: c.warn)),
              const SizedBox(height: 2),
              Text(card.$3, style: context.tt.bodySmall!.copyWith(color: c.fg)),
            ]),
          ),
        ]),
      ),
    );
  }
}

class _Note extends StatelessWidget {
  final IconData icon;
  final String text;
  const _Note({required this.icon, required this.text});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SdPanel(children: [
      Padding(
        padding: const EdgeInsets.all(16),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(icon, color: c.mute, size: 20),
          const SizedBox(width: 12),
          Expanded(child: Text(text, style: context.tt.bodyMedium!.copyWith(color: c.mute))),
        ]),
      ),
    ]);
  }
}
